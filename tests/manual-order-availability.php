<?php declare(strict_types=1);

// Run from the project root: php custom/plugins/PPOBase/tests/manual-order-availability.php
require __DIR__ . '/grouped-product-availability.php';

use PPOBase\Service\ManualOrderService;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

$reflection = new ReflectionClass(ManualOrderService::class);
$manualService = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('groupedProductService')->setValue($manualService, $service);
$expand = $reflection->getMethod('expandGroupedProductItems');
$gateway->excluded = [id('inactive'), id('other-store')];
$parentItem = ['productId' => id('bundle'), 'quantity' => 3, 'unitPrice' => 99];
$submitted = [
    $parentItem,
    ['productId' => id('inactive'), 'quantity' => 9, 'ppobaseGroupedChild' => true],
    ['productId' => id('available'), 'quantity' => 999, 'unitPrice' => 88, 'ppobaseGroupedChild' => true],
    ['productId' => id('not-assigned'), 'quantity' => 1, 'ppobaseGroupedChild' => true],
];
$expanded = $expand->invoke($manualService, $submitted, $context);
check(count($expanded) === 4, 'Manual order must rebuild only available assigned children, without duplicates or stale rows.');
check($expanded[0] === $parentItem, 'The paid parent must retain its chosen price and quantity.');
foreach (array_slice($expanded, 1) as $item) {
    check($item['quantity'] === 6 && $item['unitPrice'] === 0.0, 'Child quantities and zero prices must come from assignments, not the request.');
}
$parentItem['ppobaseRemovedGroupedChildProductIds'] = [id('available')];
$expanded = $expand->invoke($manualService, [$parentItem], $context);
check(!in_array(id('available'), array_column($expanded, 'productId'), true), 'Explicit manual child removals must be retained.');
check($expand->invoke($manualService, [$submitted[1]], $context) === [], 'An orphan submitted child must not become a free order item.');

$customer = new CustomerEntity();
$customer->assign([
    'id' => id('customer'), 'active' => true, 'boundSalesChannelId' => id('storefront'),
    'defaultBillingAddressId' => id('billing'), 'defaultShippingAddressId' => id('shipping'),
]);
$addresses = new CustomerAddressCollection();
foreach (['billing', 'shipping', 'other-customer-address'] as $name) {
    $address = new CustomerAddressEntity();
    $address->assign(['id' => id($name), 'customerId' => id($name === 'other-customer-address' ? 'other-customer' : 'customer')]);
    $addresses->add($address);
}
$customerRepository = repository(static fn (Criteria $criteria) => new CustomerCollection($criteria->getIds() === [$customer->getId()] ? [$customer] : []));
$addressRepository = repository(static function (Criteria $criteria) use ($addresses) {
    return $addresses->filter(static fn ($address) => in_array($address->getId(), $criteria->getIds(), true)
        && $address->getCustomerId() === $criteria->getFilters()[0]->getValue());
});
$reflection->getProperty('customerRepository')->setValue($manualService, $customerRepository);
$reflection->getProperty('customerAddressRepository')->setValue($manualService, $addressRepository);
$validate = $reflection->getMethod('validateCustomerContext');
$validateCustomer = static function (string $channel, array $options = []) use ($validate, $manualService, $context): void {
    $validate->invoke($manualService, id('customer'), id($channel), $options, $context->getContext());
};
$expectInvalid = static function (Closure $call, string $message): void {
    try {
        $call();
    } catch (InvalidArgumentException $error) {
        return;
    }
    throw new RuntimeException($message);
};
$validateCustomer('storefront');
$expectInvalid(fn () => $validateCustomer('other-store'), 'Bound customer must not be used in another channel.');
$customer->setBoundSalesChannelId(null);
$validateCustomer('other-store');
$validateCustomer('other-store', ['shippingAddressId' => id('billing')]);
$expectInvalid(fn () => $validateCustomer('other-store', ['shippingAddressId' => id('other-customer-address')]), 'Another customer’s address must be rejected.');
$expectInvalid(fn () => $validateCustomer('other-store', ['billingAddressId' => id('missing')]), 'Missing explicitly selected addresses must not silently fall back.');
$customer->setDefaultShippingAddressId(id('missing'));
$expectInvalid(fn () => $validateCustomer('other-store'), 'Missing default addresses must be rejected.');
$customer->setDefaultShippingAddressId(id('shipping'));
$customer->setActive(false);
$expectInvalid(fn () => $validateCustomer('other-store'), 'Inactive customers must be rejected before building a cart.');

echo "Manual order availability and customer/address checks passed.\n";

$cart = new Shopware\Core\Checkout\Cart\Cart('error-message-check');
$cart->addErrors(new Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError(
    name: 'Express', id: id('shipping-method'), reason: 'rule not matching'
));
$messages = $reflection->getMethod('getBlockingMessages')->invoke($manualService, $cart);
check(count($messages) === 1 && str_contains($messages[0], 'Express') && str_contains($messages[0], 'rule not matching'), 'Return the actual blocked method and reason instead of a generic order error.');
echo "Specific cart error checks passed.\n";
