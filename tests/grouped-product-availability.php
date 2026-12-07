<?php declare(strict_types=1);

// Run from the project root: php custom/plugins/PPOBase/tests/grouped-product-availability.php
// Database-free regression checks using the installed Shopware classes.
require dirname(__DIR__, 4) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'PPOBase\\')) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
    }
});

use Doctrine\DBAL\Connection;
use PPOBase\Entity\GroupedProduct\GroupedProductCollection;
use PPOBase\Entity\GroupedProduct\GroupedProductEntity;
use PPOBase\Service\GroupedProductService;
use PPOBase\Subscriber\GroupedProductCartSubscriber;
use PPOBase\Subscriber\GroupedProductStorefrontSubscriber;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Event\BeforeLineItemAddedEvent;
use Shopware\Core\Checkout\Cart\Event\BeforeLineItemQuantityChangedEvent;
use Shopware\Core\Checkout\Cart\Event\CartLoadedEvent;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Content\Product\Cart\ProductGatewayInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductMaxPurchaseCalculator;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\Product\ProductPage;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\HttpFoundation\Request;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function id(string $name): string
{
    return md5($name);
}

function repository(Closure $search): EntityRepository
{
    return new class($search) extends EntityRepository {
        public function __construct(private readonly Closure $search) {}

        public function search(Criteria $criteria, Context $context): EntitySearchResult
        {
            $entities = ($this->search)($criteria);

            return new EntitySearchResult('test', $entities->count(), $entities, null, $criteria, $context);
        }
    };
}

$context = new class extends SalesChannelContext {
    public function __construct()
    {
        $this->context = Context::createDefaultContext();
        $this->currency = new CurrencyEntity();
        $this->currency->setId($this->context->getCurrencyId());
        $this->currency->setSymbol('€');
    }
    public function getSalesChannelId(): string { return id('storefront'); }
};
$config = new class extends SystemConfigService {
    public function __construct() {}
    public function getInt(string $key, ?string $salesChannelId = null): int { return 100; }
};
$maxPurchase = new ProductMaxPurchaseCalculator($config);
$products = new ProductCollection();
$makeProduct = static function (string $name, array $values = []) use ($products, $maxPurchase, $context): SalesChannelProductEntity {
    $product = new SalesChannelProductEntity();
    $product->assign(array_replace([
        'id' => id($name), 'productNumber' => $name, 'name' => $name,
        'parentId' => null, 'childCount' => 0, 'stock' => 10,
        'isCloseout' => true, 'minPurchase' => 1, 'maxPurchase' => null, 'purchaseSteps' => 1,
    ], $values));
    $product->setCalculatedMaxPurchase($maxPurchase->calculate($product, $context));
    $products->add($product);

    return $product;
};
$makeProduct('bundle');
$makeProduct('available');
$makeProduct('sold-out', ['stock' => 0]);
$makeProduct('backorder', ['stock' => 0, 'isCloseout' => false]);
$makeProduct('below-minimum', ['stock' => 2, 'minPurchase' => 3]);
$makeProduct('limited', ['maxPurchase' => 2, 'minPurchase' => 3]);
$makeProduct('container', ['childCount' => 2]);
$makeProduct('inactive');
$makeProduct('other-store');
$makeProduct('link-only');
$makeProduct('variant', ['parentId' => id('container')]);

$assignments = [];
$assign = static function (string $parent, array $names) use (&$assignments): void {
    $rows = new GroupedProductCollection();
    foreach ($names as $position => $name) {
        $row = new GroupedProductEntity();
        $row->assign([
            'id' => id($parent . '-' . $name), 'parentProductId' => id($parent),
            'childProductId' => id($name), 'quantity' => 2, 'position' => $position,
        ]);
        $rows->add($row);
    }
    $assignments[id($parent)] = $rows;
};
$names = ['available', 'sold-out', 'backorder', 'below-minimum', 'limited', 'container', 'inactive', 'other-store', 'link-only', 'variant'];
$assign('bundle', $names);
$groupedRepository = repository(static function (Criteria $criteria) use (&$assignments): EntityCollection {
    return $assignments[$criteria->getFilters()[0]->getValue()] ?? new GroupedProductCollection();
});
$productRepository = repository(static function (Criteria $criteria) use ($products): EntityCollection {
    return $products->filter(static fn ($product) => in_array($product->getId(), $criteria->getIds(), true));
});
$connection = new class extends Connection {
    public array $disabled = [];
    public function __construct() {}
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        return in_array($params['id'], $this->disabled, true) ? 0 : 1;
    }
};
$gateway = new class($products) implements ProductGatewayInterface {
    public array $excluded = [];
    public int $calls = 0;
    public ?SalesChannelContext $lastContext = null;
    public function __construct(private readonly ProductCollection $products) {}
    public function get(array $ids, SalesChannelContext $context): ProductCollection
    {
        ++$this->calls;
        $this->lastContext = $context;

        // Represent products omitted by Shopware's sales-channel gateway.
        return $this->products->filter(fn ($product) => in_array($product->getId(), $ids, true)
            && !in_array($product->getId(), $this->excluded, true));
    }
};
$gateway->excluded = [id('inactive'), id('other-store')];
$service = new GroupedProductService($groupedRepository, $productRepository, $connection, $gateway);
$available = $service->getAvailableChildrenForProduct(id('bundle'), $context);
check(array_column($available, 'productNumber') === ['available', 'backorder', 'link-only', 'variant'], 'Only purchasable gateway products must be returned, in assignment order.');
check(array_keys($available) === [0, 1, 2, 3], 'Filtered children must remain a list.');
check($gateway->lastContext === $context, 'The complete sales-channel context must reach the gateway.');
check(count($service->getAllChildrenForProduct(id('bundle'), $context->getContext())) === count($names), 'Admin must retain unavailable assignments.');
check(count($service->getChildrenForProduct(id('bundle'), $context->getContext())) === count($names), 'Unfiltered assignment loading must retain its existing behavior.');

// Variants inherit grouped assignments only when they have no own assignments.
$makeProduct('bundle-variant', ['parentId' => id('bundle')]);
check($service->getAvailableChildrenForProduct(id('bundle-variant'), $context) === $available, 'Variants must inherit grouped assignments.');
$assign('bundle-variant', ['sold-out']);
check($service->getAvailableChildrenForProduct(id('bundle-variant'), $context) === [], 'Filtering all own children must not fall back to the parent bundle.');
$connection->disabled = [id('bundle')];
check($service->getAvailableChildrenForProduct(id('bundle'), $context) === [], 'Disabled bundles must have no storefront children.');
check(count($service->getAllChildrenForProduct(id('bundle'), $context->getContext())) === count($names), 'Admin must retain disabled bundle assignments.');
$connection->disabled = [];
$calls = $gateway->calls;
$makeProduct('empty');
check($service->getAvailableChildrenForProduct(id('empty'), $context) === [], 'Unassigned products must have no children.');
check($gateway->calls === $calls, 'Do not query the gateway with an empty ID list.');

// The product page must expose the same filtered list as the cart.
$storefront = new GroupedProductStorefrontSubscriber($service, $productRepository);
$page = new ProductPage();
$page->setProduct($products->get(id('bundle')));
$storefront->onProductPageLoaded(new ProductPageLoadedEvent($page, $context, new Request()));
check(array_column($page->getExtension('ppobaseGroupedProducts')->getItems(), 'childProductId') === array_column($available, 'childProductId'), 'Storefront must show only available grouped products.');
$page->setProduct($products->get(id('bundle-variant')));
$storefront->onProductPageLoaded(new ProductPageLoadedEvent($page, $context, new Request()));
check(count($page->getExtension('ppobaseGroupedProducts')) === 0, 'An entirely unavailable bundle must expose an empty storefront list.');

// Cart entry points must all use the availability-aware loader.
$subscriber = new GroupedProductCartSubscriber($service);
$cart = new Cart('availability-regression');
$parent = new LineItem(id('parent-line'), LineItem::PRODUCT_LINE_ITEM_TYPE, id('bundle'), 3);
$parent->setStackable(true);
$cart->add($parent);
$subscriber->onLineItemAdded(new BeforeLineItemAddedEvent($parent, $cart, $context));
check($cart->getLineItems()->count() === 5, 'Adding a bundle must only add its available children.');
$childId = static fn (string $name): string => 'ppobase-' . md5($parent->getId() . '-' . id($name));
foreach (['available', 'backorder', 'link-only', 'variant'] as $name) {
    $child = $cart->get($childId($name));
    check($child !== null && $child->getQuantity() === 6, 'Child quantity must follow the configured ratio.');
    check($child->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE, 'Children must remain normal products for core cart validation.');
}

// Simulate channel assignment/status changing while a cart is persisted.
$gateway->excluded[] = id('available');
$standalone = new LineItem(id('standalone'), LineItem::PRODUCT_LINE_ITEM_TYPE, id('available'));
$cart->add($standalone);
$subscriber->onCartLoaded(new CartLoadedEvent($cart, $context));
check($cart->get($childId('available')) === null, 'Saved grouped children must be removed when unavailable.');
check($cart->get($standalone->getId()) === $standalone, 'Grouped reconciliation must not touch independently added products.');

$variant = $products->get(id('variant'));
$variant->setStock(0);
$variant->setCalculatedMaxPurchase($maxPurchase->calculate($variant, $context));
$subscriber->onCartLoaded(new CartLoadedEvent($cart, $context));
check($cart->get($childId('variant')) === null, 'A saved child that sells out must be removed on cart loading.');

$parent->setQuantity(4);
$gateway->excluded[] = id('link-only');
$subscriber->onLineItemQuantityChanged(new BeforeLineItemQuantityChangedEvent($parent, $cart, $context, 3));
check($cart->get($childId('link-only')) === null, 'Quantity changes must recheck availability.');
check($cart->get($childId('backorder'))?->getQuantity() === 8, 'Available children must track parent quantity changes.');
$gateway->excluded[] = id('backorder');
$gateway->excluded[] = id('variant');
$subscriber->onCartLoaded(new CartLoadedEvent($cart, $context));
check($cart->getLineItems()->count() === 2, 'When all children become unavailable, only the parent and independent item remain.');

echo "Grouped product availability regression checks passed.\n";
