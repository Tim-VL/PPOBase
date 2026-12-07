<?php declare(strict_types=1);

namespace PPOBase\Service;

use Doctrine\DBAL\Connection;
use PPOBase\Entity\GroupedProduct\GroupedProductEntity;
use Shopware\Core\Content\Product\Cart\ProductGatewayInterface;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class GroupedProductService
{
    public function __construct(
        private readonly EntityRepository $groupedProductRepository,
        private readonly EntityRepository $productRepository,
        private readonly Connection       $connection,
        private readonly ProductGatewayInterface $productGateway
    ) {
    }

    /**
     * Returns configured children without sales-channel availability checks.
     * Storefront and manual-order callers must use getAvailableChildrenForProduct().
     *
     * @return array<int, array<string, mixed>>
     */
    public function getChildrenForProduct(string $productId, Context $context): array
    {
        $children = $this->queryChildren($productId, $context);
        if (!empty($children)) {
            return $this->isGroupedActive($productId) ? $children : [];
        }

        $product = $this->productRepository->search(new Criteria([$productId]), $context)->first();
        if ($product instanceof ProductEntity && $product->getParentId()) {
            $children = $this->queryChildren($product->getParentId(), $context);
            return (!empty($children) && $this->isGroupedActive($product->getParentId())) ? $children : [];
        }

        return [];
    }

    /**
     * Uses the same sales-channel loading and purchasability rules as the cart.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableChildrenForProduct(string $productId, SalesChannelContext $context): array
    {
        // Resolve variant assignments before filtering: unavailable variant children
        // must not cause a fallback to a different bundle on the parent product.
        $children = $this->getChildrenForProduct($productId, $context->getContext());
        if ($children === []) {
            return [];
        }

        // The cart gateway applies active status, sales-channel visibility (including
        // link-only products), inheritance and any gateway decorations/subscribers.
        $products = $this->productGateway->get(array_column($children, 'childProductId'), $context);

        return array_values(array_filter($children, static function (array $child) use ($products, $productId): bool {
            $product = $products->get($child['childProductId']);
            if (!$product instanceof SalesChannelProductEntity || $product->getId() === $productId) {
                return false;
            }

            // Match ProductCartProcessor::validateParents()/validateStock(). The
            // calculated limit accounts for closeout stock and purchase limits;
            // zero stock alone does not make a non-closeout product unpurchasable.
            // Actual quantities/steps remain subject to normal cart validation.
            return $product->getChildCount() <= 0
                && $product->getCalculatedMaxPurchase() >= ($product->getMinPurchase() ?? 1);
        }));
    }

    /**
     * Used by admin — always returns all assigned children regardless of active flag.
     */
    public function getAllChildrenForProduct(string $productId, Context $context): array
    {
        $children = $this->queryChildren($productId, $context);
        if (!empty($children)) {
            return $children;
        }

        $product = $this->productRepository->search(new Criteria([$productId]), $context)->first();
        if ($product instanceof ProductEntity && $product->getParentId()) {
            return $this->queryChildren($product->getParentId(), $context);
        }

        return [];
    }

    public function isGroupedActive(string $productId): bool
    {
        $hex   = str_replace('-', '', $productId);
        $value = $this->connection->fetchOne(
            'SELECT is_grouped_active FROM ppobase_product_extension WHERE product_id = UNHEX(:id)',
            ['id' => $hex]
        );

        return $value === false || (bool) $value;
    }

    /** @return array<int, array<string, mixed>> */
    private function queryChildren(string $parentProductId, Context $context): array
    {
        // Step 1: fetch grouped-product rows (just FK data + sort order)
        $gCriteria = new Criteria();
        $gCriteria->addFilter(new EqualsFilter('parentProductId', $parentProductId));
        $gCriteria->addSorting(new FieldSorting('position', FieldSorting::ASCENDING));

        $rows = $this->groupedProductRepository->search($gCriteria, $context);
        if ($rows->count() === 0) {
            return [];
        }

        // Step 2: load products DIRECTLY so DAL generates the inheritance COALESCE SQL
        // that merges variant translations with parent translations automatically.
        // Loading through association (childProduct.translations) bypasses this mechanism.
        $childIds = array_values(array_map(
            static fn(GroupedProductEntity $r) => $r->getChildProductId(),
            $rows->getElements()
        ));

        $pCriteria = new Criteria($childIds);
        $pCriteria->addAssociation('cover.media');
        $pCriteria->addAssociation('options.group');

        $products = $this->productRepository->search($pCriteria, $context);
        $parents = $this->loadParents($products->getElements(), $context);

        // Step 3: build output in original sort order
        $children = [];
        /** @var GroupedProductEntity $row */
        foreach ($rows->getElements() as $row) {
            $child = $products->get($row->getChildProductId());
            if (!$child) {
                continue;
            }
            $parent = $parents[$child->getParentId()] ?? null;

            $unitPrice = $this->getGrossPrice($child, $parent);
            $qty       = $row->getQuantity();
            $children[] = [
                'id'             => $row->getId(),
                'childProductId' => $row->getChildProductId(),
                'quantity'       => $qty,
                'position'       => $row->getPosition(),
                'productName'    => $this->getDisplayName($child, $parent),
                'productNumber'  => $child->getProductNumber() ?? '',
                'coverUrl'       => $this->getCoverUrl($child, $parent),
                'price'          => $unitPrice,
                'subtotal'       => $unitPrice !== null ? round($unitPrice * $qty, 2) : null,
            ];
        }

        return $children;
    }

    /**
     * @param array<string, ProductEntity> $products
     *
     * @return array<string, ProductEntity>
     */
    private function loadParents(array $products, Context $context): array
    {
        $parentIds = [];
        foreach ($products as $product) {
            if ($product instanceof ProductEntity && $product->getParentId()) {
                $parentIds[] = $product->getParentId();
            }
        }

        $parentIds = array_values(array_unique($parentIds));
        if (empty($parentIds)) {
            return [];
        }

        $criteria = new Criteria($parentIds);
        $criteria->addAssociation('cover.media');

        $parents = [];
        foreach ($this->productRepository->search($criteria, $context)->getElements() as $parent) {
            if ($parent instanceof ProductEntity) {
                $parents[$parent->getId()] = $parent;
            }
        }

        return $parents;
    }

    private function getDisplayName(ProductEntity $product, ?ProductEntity $parent): string
    {
        $productNumber = $product->getProductNumber() ?? '';

        $name = ($product->getTranslated()['name'] ?? null)
            ?: $product->getName()
            ?: ($parent?->getTranslated()['name'] ?? null)
            ?: $parent?->getName();

        if ($parent && $name === $productNumber) {
            $name = ($parent->getTranslated()['name'] ?? null) ?: $parent->getName() ?: $name;
        }

        if ($parent && $product->getOptions() && $product->getOptions()->count() > 0) {
            $optionNames = [];
            foreach ($product->getOptions() as $option) {
                $optionName = $option->getTranslated()['name'] ?? $option->getName();
                if ($optionName) {
                    $optionNames[] = $optionName;
                }
            }

            if (!empty($optionNames)) {
                $name .= ' (' . implode(', ', $optionNames) . ')';
            }
        }

        return $name ?: $productNumber;
    }

    private function getCoverUrl(ProductEntity $product, ?ProductEntity $parent): ?string
    {
        if ($product->getCover()?->getMedia()) {
            return $product->getCover()->getMedia()->getUrl();
        }

        return $parent?->getCover()?->getMedia()?->getUrl();
    }

    private function getGrossPrice(ProductEntity $product, ?ProductEntity $parent): ?float
    {
        $priceCollection = $product->getPrice() ?? $parent?->getPrice();
        if ($priceCollection === null || $priceCollection->count() === 0) {
            return null;
        }

        $price = $priceCollection->first();

        return $price ? $price->getGross() : null;
    }
}
