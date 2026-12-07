<?php declare(strict_types=1);

namespace PPOBase\Service;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryProcessor;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Order\OrderConversionContext;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Content\Product\Cart\ProductGatewayInterface;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilter;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;

class ManualOrderService
{
    public function __construct(
        private readonly AbstractSalesChannelContextFactory $salesChannelContextFactory,
        private readonly CartRuleLoader $cartRuleLoader,
        private readonly OrderConverter $orderConverter,
        private readonly EntityRepository $orderRepository,
        private readonly EntityRepository $customerRepository,
        private readonly EntityRepository $customerAddressRepository,
        private readonly EntityRepository $productRepository,
        private readonly EntityRepository $salesChannelRepository,
        private readonly EntityRepository $shippingMethodRepository,
        private readonly EntityRepository $paymentMethodRepository,
        private readonly ActivityLogService $activityLogService,
        private readonly GroupedProductService $groupedProductService,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly ProductGatewayInterface $productGateway,
        private readonly AbstractShippingMethodRoute $shippingMethodRoute,
        private readonly AbstractPaymentMethodRoute $paymentMethodRoute
    ) {
    }

    /**
     * Create a real Shopware order using the cart-to-order pipeline.
     *
     * @return array{success: bool, orderId: string, orderNumber: string}
     */
    public function createOrder(array $payload, Context $context): array
    {
        $customerId = $payload['customerId'];
        [$cart, $salesChannelContext, $items] = $this->buildCart($payload, $context);

        if ($cart->getLineItems()->count() === 0 || $cart->getErrors()->blockOrder()) {
            throw new \InvalidArgumentException(implode(' ', $this->getBlockingMessages($cart)) ?: 'No purchasable products remain in the order.');
        }
        // Never leave free grouped children behind if core validation removed
        // their paid parent (for example after switching the sales channel).
        $remainingProducts = [];
        foreach ($cart->getLineItems() as $lineItem) {
            if (!$lineItem->getPayloadValue('ppobase_grouped_child')) {
                $remainingProducts[] = $lineItem->getReferencedId();
            }
        }
        foreach ($items as $item) {
            if (empty($item['ppobaseGroupedChild']) && !\in_array($item['productId'], $remainingProducts, true)) {
                throw new \InvalidArgumentException('An ordered product is no longer available in this sales channel. Remove or replace it before creating the order.');
            }
        }

        // 4. Convert cart to order data array
        $conversionContext = new OrderConversionContext();
        $orderData = $this->orderConverter->convertToOrder($cart, $salesChannelContext, $conversionContext);

        // Store selected shipping method so print/export can fall back even if deliveries are missing.
        $customFields = $orderData['customFields'] ?? [];
        $customFields['ppobase_shipping_method_id'] = $payload['shippingMethodId'];
        $shippingMethod = $this->shippingMethodRepository->search(new Criteria([$payload['shippingMethodId']]), $context)->first();
        if ($shippingMethod) {
            $customFields['ppobase_shipping_method_name'] = $shippingMethod->getTranslation('name') ?? $shippingMethod->getName();
        }
        $orderData['customFields'] = $customFields;

        // Store order reference in custom fields if provided
        if (!empty($payload['orderReference'])) {
            $customFields = $orderData['customFields'] ?? [];
            $customFields['ppobase_order_reference'] = $payload['orderReference'];
            $orderData['customFields'] = $customFields;
        }

        // Store shipping date in custom fields if provided
        if (!empty($payload['shippingDate'])) {
            $customFields = $orderData['customFields'] ?? [];
            $customFields['ppobase_shipping_date'] = $payload['shippingDate'];
            $orderData['customFields'] = $customFields;
        }

        // Store notes in custom fields if provided
        if (!empty($payload['notes'])) {
            $customFields = $orderData['customFields'] ?? [];
            $customFields['ppobase_order_notes'] = $payload['notes'];
            $orderData['customFields'] = $customFields;

            // Also map to Shopware's built-in internal comment field so it shows up consistently
            // across the admin and can be printed from the order later.
            $orderData['internalComment'] = $payload['notes'];
        }

        // Mark as manual order (use string 'yes' so DAL EqualsFilter works without registered custom field)
        $customFields = $orderData['customFields'] ?? [];
        $customFields['ppobase_manual_order'] = 'yes';
        $orderData['customFields'] = $customFields;

        // 5. Persist the order
        $this->orderRepository->create([$orderData], $context);

        $orderId = $orderData['id'];

        // 6. Retrieve order number
        $criteria = new Criteria([$orderId]);
        $order = $this->orderRepository->search($criteria, $context)->first();
        $orderNumber = $order ? $order->getOrderNumber() : 'N/A';

        // 7. Dispatch order placed event if confirmation is requested
        if (!empty($payload['sendConfirmation']) && $order instanceof OrderEntity) {
            // Reload order with all associations needed for the event
            $fullCriteria = new Criteria([$orderId]);
            $fullCriteria->addAssociation('orderCustomer');
            $fullCriteria->addAssociation('lineItems');
            $fullCriteria->addAssociation('deliveries');
            $fullCriteria->addAssociation('transactions');
            $fullOrder = $this->orderRepository->search($fullCriteria, $context)->first();

            if ($fullOrder instanceof OrderEntity) {
                $event = new CheckoutOrderPlacedEvent($salesChannelContext, $fullOrder);
                $this->eventDispatcher->dispatch($event);
            }
        }

        // 8. Get customer name for logging
        $customerName = 'Unknown';
        $customerCriteria = new Criteria([$customerId]);
        $customer = $this->customerRepository->search($customerCriteria, $context)->first();
        if ($customer) {
            $customerName = $customer->getFirstName() . ' ' . $customer->getLastName();
        }

        $total = $order ? $order->getAmountTotal() : 0.0;

        // 9. Log activity
        $this->activityLogService->logManualOrderCreated($orderId, $orderNumber, $customerName, $total, $context);

        return [
            'success' => true,
            'orderId' => $orderId,
            'orderNumber' => $orderNumber,
        ];
    }

    /** @return array{Cart, SalesChannelContext, array} */
    private function buildCart(array $payload, Context $context): array
    {
        $salesChannelContext = $this->createOrderContext($payload, $context);
        $token = $salesChannelContext->getToken();

        // 2. Create cart with line items
        $cart = new Cart($token);
        $lineItems = [];
        $items = $this->expandGroupedProductItems(($payload['items'] ?? []), $salesChannelContext);

        foreach ($items as $item) {
            $lineItemId = Uuid::randomHex();
            $lineItem = new LineItem($lineItemId, LineItem::PRODUCT_LINE_ITEM_TYPE, $item['productId'], (int) $item['quantity']);
            $lineItem->setStackable(true);
            $lineItem->setRemovable(true);

            if (!empty($item['ppobaseGroupedChild'])) {
                $lineItem->setPayloadValue('ppobase_grouped_child', true);
                $lineItem->setPayloadValue('ppobase_manual_order_grouped_child', true);
                if (!empty($item['ppobaseGroupedParentProductId'])) {
                    $lineItem->setPayloadValue('ppobase_grouped_parent_product_id', $item['ppobaseGroupedParentProductId']);
                }
                if (!empty($item['ppobaseChildBaseQty'])) {
                    $lineItem->setPayloadValue('ppobase_child_base_qty', (int) $item['ppobaseChildBaseQty']);
                }
            } else {
                $lineItem->setPayloadValue('ppobase_skip_grouped_children', true);
                if (!empty($item['ppobaseRemovedGroupedChildProductIds']) && \is_array($item['ppobaseRemovedGroupedChildProductIds'])) {
                    $lineItem->setPayloadValue('ppobase_removed_child_product_ids', $item['ppobaseRemovedGroupedChildProductIds']);
                }
            }

            // Price override: only override unit price, let the product's own tax rate be resolved by the cart processor
            if (isset($item['unitPrice']) && $item['unitPrice'] !== null) {
                // Resolve tax rules in the customer's delivery-country context.
                $productEntity = $this->productGateway->get([$item['productId']], $salesChannelContext)->first();
                $taxRules = $productEntity instanceof SalesChannelProductEntity
                    ? $productEntity->getCalculatedPrice()->getTaxRules()
                    : new TaxRuleCollection([new TaxRule(0)]);

                $priceDefinition = new QuantityPriceDefinition(
                    (float) $item['unitPrice'],
                    $taxRules,
                    (int) $item['quantity']
                );
                $lineItem->setPriceDefinition($priceDefinition);

                // Mark as custom price so the ProductCartProcessor does NOT overwrite it
                $lineItem->addExtension(ProductCartProcessor::CUSTOM_PRICE, new ArrayEntity());
            }

            $lineItems[] = $lineItem;
        }

        $cart->addLineItems(new LineItemCollection($lineItems));

        // 3. Process/calculate the cart (with permission to keep custom prices)
        $cartBehavior = new CartBehavior([
            CheckoutPermissions::ALLOW_PRODUCT_PRICE_OVERWRITES => true,
            CheckoutPermissions::SKIP_CART_PERSISTENCE => true,
        ]);
        $cart = $this->cartRuleLoader->loadByCart($salesChannelContext, $cart, $cartBehavior, true)->getCart();

        // 3b. Override shipping costs if a custom shipping price was provided.
        // We must do this via a second cart calculation, otherwise the order totals might not include the custom shipping.
        if (isset($payload['shippingCosts']) && $payload['shippingCosts'] !== null && $payload['shippingCosts'] !== '') {
            $shippingCostValue = (float) $payload['shippingCosts'];
            // Use the first line item's tax rate for shipping tax, or default to 0
            $shippingTaxRate = 0.0;
            if ($cart->getLineItems()->count() > 0) {
                $firstItem = $cart->getLineItems()->first();
                if ($firstItem && $firstItem->getPrice() && $firstItem->getPrice()->getCalculatedTaxes()->count() > 0) {
                    $shippingTaxRate = $firstItem->getPrice()->getCalculatedTaxes()->first()->getTaxRate();
                }
            }

            $shippingTaxAmount = $shippingCostValue - ($shippingCostValue / (1 + $shippingTaxRate / 100));
            $calculatedTax = new CalculatedTax($shippingTaxAmount, $shippingTaxRate, $shippingCostValue);
            $shippingPrice = new CalculatedPrice(
                $shippingCostValue,
                $shippingCostValue,
                new CalculatedTaxCollection([$calculatedTax]),
                new TaxRuleCollection([new TaxRule($shippingTaxRate)]),
                1 // Shipping price represents one shipping charge.
            );

            $cart->addExtension(DeliveryProcessor::MANUAL_SHIPPING_COSTS, $shippingPrice);

            $recalcBehavior = new CartBehavior([
                CheckoutPermissions::ALLOW_PRODUCT_PRICE_OVERWRITES => true,
                CheckoutPermissions::SKIP_CART_PERSISTENCE => true,
                CheckoutPermissions::SKIP_DELIVERY_PRICE_RECALCULATION => true,
            ]);
            $cart = $this->cartRuleLoader->loadByCart($salesChannelContext, $cart, $recalcBehavior)->getCart();
        }

        return [$cart, $salesChannelContext, $items];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function expandGroupedProductItems(array $items, SalesChannelContext $context): array
    {
        $expanded = [];

        foreach ($items as $item) {
            // Rebuild grouped children from current assignments and availability.
            // Submitted preview rows may be stale, duplicated or no longer assigned.
            if (empty($item['productId']) || !empty($item['ppobaseGroupedChild'])) {
                continue;
            }
            $expanded[] = $item;

            $parentProductId = (string) $item['productId'];
            $parentQuantity = max(1, (int) ($item['quantity'] ?? 1));
            $removedChildIds = $item['ppobaseRemovedGroupedChildProductIds'] ?? [];
            if (!\is_array($removedChildIds)) {
                $removedChildIds = [];
            }

            foreach ($this->groupedProductService->getAvailableChildrenForProduct($parentProductId, $context) as $child) {
                $childProductId = (string) ($child['childProductId'] ?? '');
                if ($childProductId === '' || \in_array($childProductId, $removedChildIds, true)) {
                    continue;
                }
                $baseQuantity = max(1, (int) ($child['quantity'] ?? 1));
                $expanded[] = [
                    'productId' => $childProductId,
                    'quantity' => $parentQuantity * $baseQuantity,
                    'unitPrice' => 0.0,
                    'ppobaseGroupedChild' => true,
                    'ppobaseGroupedParentProductId' => $parentProductId,
                    'ppobaseChildBaseQty' => $baseQuantity,
                ];
            }
        }

        return $expanded;
    }

    /** @return array<int, array<string, mixed>> */
    public function getAvailableGroupedProducts(string $productId, string $salesChannelId, array $options, Context $context): array
    {
        if (!Uuid::isValid($productId) || !Uuid::isValid($salesChannelId)) {
            throw new \InvalidArgumentException('A valid product and sales channel are required.');
        }

        [, $salesChannelContext] = $this->buildCart(array_replace($options, ['salesChannelId' => $salesChannelId]), $context);

        return $this->groupedProductService->getAvailableChildrenForProduct($productId, $salesChannelContext);
    }

    private function createOrderContext(array $payload, Context $context): SalesChannelContext
    {
        $salesChannelId = $payload['salesChannelId'] ?? '';
        if (!Uuid::isValid($salesChannelId)) {
            throw new \InvalidArgumentException('Please select a sales channel.');
        }
        $channel = $this->salesChannelRepository->search(new Criteria([$salesChannelId]), $context)->first();
        if (!$channel || !$channel->getActive()) {
            throw new \InvalidArgumentException('The selected sales channel is inactive or no longer exists.');
        }
        if (!empty($payload['customerId'])) {
            $this->validateCustomerContext($payload['customerId'], $salesChannelId, $payload, $context);
        }
        $options = [];
        foreach ([
            'customerId' => SalesChannelContextService::CUSTOMER_ID,
            'billingAddressId' => SalesChannelContextService::BILLING_ADDRESS_ID,
            'shippingAddressId' => SalesChannelContextService::SHIPPING_ADDRESS_ID,
            'shippingMethodId' => SalesChannelContextService::SHIPPING_METHOD_ID,
            'paymentMethodId' => SalesChannelContextService::PAYMENT_METHOD_ID,
        ] as $key => $option) {
            if (!empty($payload[$key])) $options[$option] = $payload[$key];
        }
        $salesChannelContext = $this->salesChannelContextFactory->create(Uuid::randomHex(), $salesChannelId, $options);
        if (!empty($payload['customerId']) && $salesChannelContext->getCustomer()?->getId() !== $payload['customerId']) {
            throw new \InvalidArgumentException('The customer is not available in the selected sales channel. Please select the customer’s sales channel.');
        }

        return $salesChannelContext;
    }

    /**
     * A disposable cart provides the same rules for the form and order submission.
     * No order is written and SKIP_CART_PERSISTENCE prevents abandoned preview carts.
     */
    public function getOrderPreview(array $payload, Context $context): array
    {
        [$cart, $salesChannelContext] = $this->buildCart($payload, $context);
        $request = new Request(['onlyAvailable' => true]);
        $shippingMethods = $this->shippingMethodRoute->load($request, $salesChannelContext, new Criteria())->getShippingMethods();
        $paymentMethods = $this->paymentMethodRoute->load($request, $salesChannelContext, new Criteria())->getPaymentMethods();
        $mapMethod = static fn ($method): array => ['id' => $method->getId(), 'name' => $method->getTranslation('name') ?? $method->getName()];
        $ids = array_values(array_unique(array_column($payload['items'] ?? [], 'productId')));
        $products = [];
        if ($ids !== []) {
            foreach ($this->productGateway->get($ids, $salesChannelContext) as $product) {
                if (!$this->isPurchasable($product)) continue;
                $products[$product->getId()] = $this->formatSalesChannelProduct($product);
            }
        }

        return [
            'shippingMethods' => array_values(array_map($mapMethod, $shippingMethods->getElements())),
            'paymentMethods' => array_values(array_map($mapMethod, $paymentMethods->getElements())),
            'defaultShippingMethodId' => $salesChannelContext->getSalesChannel()->getShippingMethodId(),
            'defaultPaymentMethodId' => $salesChannelContext->getSalesChannel()->getPaymentMethodId(),
            'products' => $products,
            'errors' => $this->getBlockingMessages($cart),
            'currencyId' => $salesChannelContext->getCurrencyId(),
            'currency' => $salesChannelContext->getCurrency()->getIsoCode(),
        ];
    }

    private function getBlockingMessages(Cart $cart): array
    {
        $messages = [];
        foreach ($cart->getErrors() as $error) {
            if ($error->blockOrder()) {
                $messages[] = $error->getTranslatedMessage() ?: $error->getMessage();
            }
        }

        return array_values(array_unique($messages));
    }

    private function isPurchasable($product): bool
    {
        return $product instanceof SalesChannelProductEntity
            && $product->getChildCount() <= 0
            && $product->getCalculatedMaxPurchase() >= ($product->getMinPurchase() ?? 1);
    }

    private function formatSalesChannelProduct(SalesChannelProductEntity $product): array
    {
        $name = $product->getTranslation('name') ?? $product->getName() ?? '';
        $options = [];
        foreach ($product->getOptions() ?? [] as $option) {
            $options[] = $option->getTranslation('name') ?? $option->getName();
        }
        $price = $product->getCalculatedPrice();

        return [
            'id' => $product->getId(),
            'name' => $name . ($options ? ' (' . implode(', ', $options) . ')' : ''),
            'productNumber' => $product->getProductNumber(),
            'price' => $price->getUnitPrice(),
            'stock' => $product->getStock(),
            'taxRate' => $price->getTaxRules()->first()?->getTaxRate() ?? 0,
            'minPurchase' => $product->getMinPurchase() ?? 1,
            'maxPurchase' => $product->getCalculatedMaxPurchase(),
            'purchaseSteps' => $product->getPurchaseSteps() ?? 1,
            'ean' => $product->getEan(),
            'isVariant' => $product->getParentId() !== null,
        ];
    }

    private function validateCustomerContext(string $customerId, string $salesChannelId, array $options, Context $context): void
    {
        $customer = $this->customerRepository->search(new Criteria([$customerId]), $context)->first();
        if (!$customer instanceof CustomerEntity || !$customer->getActive()) {
            throw new \InvalidArgumentException('Please select an active customer.');
        }
        if ($customer->getBoundSalesChannelId() !== null && $customer->getBoundSalesChannelId() !== $salesChannelId) {
            throw new \InvalidArgumentException('This customer is bound to another sales channel. Select the customer’s assigned sales channel before creating the order.');
        }

        // Shopware can fall back silently when an address is missing. Validate both
        // explicit selections and defaults so the order uses this customer's addresses.
        foreach ([
            $options['billingAddressId'] ?? $customer->getDefaultBillingAddressId(),
            $options['shippingAddressId'] ?? $customer->getDefaultShippingAddressId(),
        ] as $addressId) {
            if (!$addressId || !Uuid::isValid($addressId)) {
                throw new \InvalidArgumentException('The customer needs valid billing and shipping addresses.');
            }
            $criteria = new Criteria([$addressId]);
            $criteria->addFilter(new EqualsFilter('customerId', $customerId));
            if ($this->customerAddressRepository->search($criteria, $context)->count() === 0) {
                throw new \InvalidArgumentException('The selected billing or shipping address does not belong to this customer. Please select the address again.');
            }
        }
    }

    /**
     * Create a new customer inline. Returns the new customer ID.
     */
    public function createCustomer(array $data, string $salesChannelId, Context $context): string
    {
        // Get default customer group from the sales channel
        $scCriteria = new Criteria([$salesChannelId]);
        $salesChannel = $this->salesChannelRepository->search($scCriteria, $context)->first();
        $customerGroupId = $salesChannel ? $salesChannel->getCustomerGroupId() : null;

        $customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();

        $salutationId = $data['salutationId'] ?? null;

        $customerData = [
            'id' => $customerId,
            'salesChannelId' => $salesChannelId,
            'groupId' => $customerGroupId,
            'defaultPaymentMethodId' => $salesChannel ? $salesChannel->getPaymentMethodId() : null,
            'languageId' => $salesChannel ? $salesChannel->getLanguageId() : Defaults::LANGUAGE_SYSTEM,
            'customerNumber' => $this->generateCustomerNumber($context),
            'firstName' => $data['firstName'],
            'lastName' => $data['lastName'],
            'email' => $data['email'],
            'password' => bin2hex(random_bytes(16)),
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [
                [
                    'id' => $addressId,
                    'firstName' => $data['firstName'],
                    'lastName' => $data['lastName'],
                    'street' => $data['street'] ?? '',
                    'zipcode' => $data['zipcode'] ?? '',
                    'city' => $data['city'] ?? '',
                    'countryId' => $data['countryId'],
                    'phoneNumber' => $data['phone'] ?? null,
                    'company' => $data['company'] ?? null,
                    'salutationId' => $salutationId,
                ],
            ],
        ];

        if ($salutationId) {
            $customerData['salutationId'] = $salutationId;
        }

        $this->customerRepository->create([$customerData], $context);

        $customerName = $data['firstName'] . ' ' . $data['lastName'];
        $this->activityLogService->logManualCustomerCreated($customerId, $customerName, $data['email'], $context);

        return $customerId;
    }

    /**
     * Create a new shipping address for an existing customer. Returns the new address ID.
     */
    public function createCustomerAddress(string $customerId, array $data, Context $context): string
    {
        $addressId = Uuid::randomHex();

        $addressData = [
            'id' => $addressId,
            'customerId' => $customerId,
            'firstName' => $data['firstName'],
            'lastName' => $data['lastName'],
            'street' => $data['street'] ?? '',
            'zipcode' => $data['zipcode'] ?? '',
            'city' => $data['city'] ?? '',
            'countryId' => $data['countryId'],
            'phoneNumber' => $data['phone'] ?? null,
            'company' => $data['company'] ?? null,
            'additionalAddressLine1' => $data['additionalAddressLine1'] ?? null,
        ];

        if (!empty($data['salutationId'])) {
            $addressData['salutationId'] = $data['salutationId'];
        }

        $this->customerAddressRepository->create([$addressData], $context);

        return $addressId;
    }

    /**
     * Search existing customers by name, email, or customer number.
     */
    public function searchCustomers(string $term, Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new ContainsFilter('firstName', $term),
            new ContainsFilter('lastName', $term),
            new ContainsFilter('email', $term),
            new ContainsFilter('customerNumber', $term),
            new ContainsFilter('company', $term),
        ]));
        $criteria->addAssociation('defaultBillingAddress');
        $criteria->addAssociation('boundSalesChannel');
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addSorting(new FieldSorting('lastName', FieldSorting::ASCENDING));
        $criteria->setLimit(20);

        $result = $this->customerRepository->search($criteria, $context);

        $customers = [];
        foreach ($result->getEntities() as $customer) {
            $address = $customer->getDefaultBillingAddress();
            $customers[] = [
                'id' => $customer->getId(),
                'customerNumber' => $customer->getCustomerNumber(),
                'firstName' => $customer->getFirstName(),
                'lastName' => $customer->getLastName(),
                'email' => $customer->getEmail(),
                'company' => $customer->getCompany(),
                'city' => $address ? $address->getCity() : null,
                'boundSalesChannelId' => $customer->getBoundSalesChannelId(),
                'salesChannelId' => $customer->getSalesChannelId(),
                'boundSalesChannelName' => $customer->getBoundSalesChannel()?->getTranslation('name') ?? $customer->getBoundSalesChannel()?->getName(),
                'defaultShippingAddressId' => $customer->getDefaultShippingAddressId(),
            ];
        }

        return $customers;
    }

    /** Search purchasable products using the selected order context and cart rules. */
    public function searchProducts(string $term, string $salesChannelId, Context $context, array $options = []): array
    {
        [, $salesChannelContext] = $this->buildCart(array_replace($options, ['salesChannelId' => $salesChannelId]), $context);
        $criteria = new Criteria();
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new ContainsFilter('name', $term),
            new ContainsFilter('productNumber', $term),
            new ContainsFilter('ean', $term),
        ]));
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsFilter('childCount', 0), new EqualsFilter('childCount', null),
        ]));
        $criteria->addFilter(new ProductCloseoutFilter());
        $criteria->addAssociation('options.group');
        $criteria->addSorting(new FieldSorting('name', FieldSorting::ASCENDING));
        $criteria->setLimit(25);
        $products = [];
        foreach ($this->salesChannelProductRepository->search($criteria, $salesChannelContext)->getEntities() as $product) {
            if ($this->isPurchasable($product)) $products[] = $this->formatSalesChannelProduct($product);
        }

        return $products;
    }

    /**
     * Return all active sales channels.
     */
    public function getSalesChannels(Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addFilter(new EqualsAnyFilter('typeId', [Defaults::SALES_CHANNEL_TYPE_STOREFRONT, Defaults::SALES_CHANNEL_TYPE_API]));
        $criteria->addSorting(new FieldSorting('name', FieldSorting::ASCENDING));

        $result = $this->salesChannelRepository->search($criteria, $context);

        $channels = [];
        foreach ($result->getEntities() as $channel) {
            $channels[] = [
                'id' => $channel->getId(),
                'name' => $channel->getTranslation('name') ?? $channel->getName(),
                'type' => $channel->getTypeId(),
            ];
        }

        return $channels;
    }

    /**
     * Return shipping methods available for the given sales channel.
     */
    public function getShippingMethods(string $salesChannelId, Context $context): array
    {
        return $this->getOrderPreview(['salesChannelId' => $salesChannelId], $context)['shippingMethods'];
    }

    public function getPaymentMethods(string $salesChannelId, Context $context): array
    {
        return $this->getOrderPreview(['salesChannelId' => $salesChannelId], $context)['paymentMethods'];
    }

    /**
     * Return all addresses for a customer.
     */
    public function getCustomerAddresses(string $customerId, Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('customerId', $customerId));
        $criteria->addAssociation('country');
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        $result = $this->customerAddressRepository->search($criteria, $context);

        $addresses = [];
        foreach ($result->getEntities() as $address) {
            $addresses[] = [
                'id' => $address->getId(),
                'firstName' => $address->getFirstName(),
                'lastName' => $address->getLastName(),
                'street' => $address->getStreet(),
                'zipcode' => $address->getZipcode(),
                'city' => $address->getCity(),
                'countryId' => $address->getCountryId(),
                'countryName' => $address->getCountry() ? ($address->getCountry()->getTranslation('name') ?? $address->getCountry()->getName()) : null,
                'company' => $address->getCompany(),
                'phoneNumber' => $address->getPhoneNumber(),
                'additionalAddressLine1' => $address->getAdditionalAddressLine1(),
            ];
        }

        return $addresses;
    }

    /**
     * Load full order details for printing/export.
     */
    public function updateManualOrder(string $orderId, array $data, Context $context): void
    {
        $customFields = [];

        if (array_key_exists('notes', $data)) {
            $notes = $data['notes'] ?? '';
            $customFields['ppobase_order_notes'] = $notes;
        }

        if (array_key_exists('orderReference', $data)) {
            $customFields['ppobase_order_reference'] = $data['orderReference'] ?? '';
        }

        if (array_key_exists('shippingDate', $data)) {
            $customFields['ppobase_shipping_date'] = $data['shippingDate'] ?: null;
        }

        $updateData = ['id' => $orderId];

        if (!empty($customFields)) {
            $updateData['customFields'] = $customFields;
        }

        if (array_key_exists('notes', $data)) {
            $updateData['internalComment'] = $data['notes'] ?? '';
        }

        $this->orderRepository->update([$updateData], $context);
    }

    public function getOrderForPrint(string $orderId, Context $context): array
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('addresses');
        $criteria->addAssociation('addresses.country');
        $criteria->addAssociation('deliveries');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('deliveries.shippingOrderAddress');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('transactions.paymentMethod');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('salesChannel');

        $order = $this->orderRepository->search($criteria, $context)->first();

        if (!$order) {
            return [];
        }

        return $this->buildOrderForPrintFromEntity($order, $context);
    }

    /**
     * Generate a CSV export for multiple manual orders.
     *
     * @param array<string> $orderIds If provided, only these order IDs will be exported
     */
    public function generateManualOrdersCsvBulk(Context $context, array $orderIds = [], string $term = '', int $limit = 1000): string
    {
        $term = trim($term);

        if ($limit <= 0) {
            $limit = 1000;
        }
        if ($limit > 2000) {
            $limit = 2000;
        }

        $criteria = new Criteria($orderIds ?: null);
        $criteria->addFilter(new EqualsFilter('customFields.ppobase_manual_order', 'yes'));
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('addresses');
        $criteria->addAssociation('addresses.country');
        $criteria->addAssociation('deliveries');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('deliveries.shippingOrderAddress');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('transactions.paymentMethod');
        $criteria->addAssociation('currency');
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        if (empty($orderIds)) {
            $criteria->setLimit($limit);
        }

        if ($term !== '' && empty($orderIds)) {
            $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new ContainsFilter('orderNumber', $term),
                new ContainsFilter('orderCustomer.firstName', $term),
                new ContainsFilter('orderCustomer.lastName', $term),
                new ContainsFilter('orderCustomer.email', $term),
                new ContainsFilter('customFields.ppobase_order_reference', $term),
                new ContainsFilter('customFields.ppobase_order_notes', $term),
            ]));
        }

        $result = $this->orderRepository->search($criteria, $context);

        $ordersData = [];
        foreach ($result->getEntities() as $order) {
            if (!$order instanceof OrderEntity) {
                continue;
            }
            $ordersData[] = $this->buildOrderForPrintFromEntity($order, $context);
        }

        return $this->generateCsvFromOrderDataList($ordersData);
    }

    private function buildOrderForPrintFromEntity(OrderEntity $order, Context $context): array
    {
        $customer = $order->getOrderCustomer();
        $currency = $order->getCurrency() ? $order->getCurrency()->getIsoCode() : 'EUR';

        // Billing address
        $billingAddress = null;
        $billingAddressId = $order->getBillingAddressId();
        if ($order->getAddresses()) {
            foreach ($order->getAddresses() as $addr) {
                if ($addr->getId() === $billingAddressId) {
                    $billingAddress = $this->formatOrderAddress($addr);
                    break;
                }
            }
        }

        // Shipping address
        $shippingAddress = null;
        $deliveries = $order->getDeliveries();
        $shippingMethodName = null;
        if ($deliveries && $deliveries->count() > 0) {
            $delivery = $deliveries->first();
            $shippingMethodName = $delivery->getShippingMethod() ? ($delivery->getShippingMethod()->getTranslation('name') ?? $delivery->getShippingMethod()->getName()) : null;
            $shippingAddr = $delivery->getShippingOrderAddress();
            if ($shippingAddr) {
                $shippingAddress = $this->formatOrderAddress($shippingAddr);
            }
        }
        if (!$shippingMethodName) {
            $customFields = $order->getCustomFields() ?? [];
            $shippingMethodName = $customFields['ppobase_shipping_method_name'] ?? null;
            if (!$shippingMethodName && !empty($customFields['ppobase_shipping_method_id'])) {
                $shippingMethod = $this->shippingMethodRepository->search(new Criteria([$customFields['ppobase_shipping_method_id']]), $context)->first();
                if ($shippingMethod) {
                    $shippingMethodName = $shippingMethod->getTranslation('name') ?? $shippingMethod->getName();
                }
            }
        }

        // Payment method
        $paymentMethodName = null;
        $transactions = $order->getTransactions();
        if ($transactions && $transactions->count() > 0) {
            $transaction = $transactions->last();
            $paymentMethodName = $transaction->getPaymentMethod() ? ($transaction->getPaymentMethod()->getTranslation('name') ?? $transaction->getPaymentMethod()->getName()) : null;
        }

        // Line items
        $items = [];
        $subtotal = 0;
        $taxAmount = 0;
        if ($order->getLineItems()) {
            foreach ($order->getLineItems() as $lineItem) {
                $unitPrice = $lineItem->getUnitPrice();
                $totalPrice = $lineItem->getTotalPrice();
                $qty = $lineItem->getQuantity();

                $taxRate = 0;
                $lineTax = 0;
                if ($lineItem->getPrice() && $lineItem->getPrice()->getCalculatedTaxes()) {
                    foreach ($lineItem->getPrice()->getCalculatedTaxes() as $tax) {
                        $taxRate = $tax->getTaxRate();
                        $lineTax += $tax->getTax();
                    }
                }

                $subtotal += $totalPrice;
                $taxAmount += $lineTax;

                $items[] = [
                    'productName' => $lineItem->getLabel(),
                    'productNumber' => $lineItem->getPayload()['productNumber'] ?? '',
                    'quantity' => $qty,
                    'unitPrice' => round($unitPrice, 2),
                    'taxRate' => $taxRate,
                    'taxAmount' => round($lineTax, 2),
                    'totalPrice' => round($totalPrice, 2),
                ];
            }
        }

        return [
            'orderId' => $order->getId(),
            'orderNumber' => $order->getOrderNumber(),
            'orderDate' => $order->getOrderDateTime()->format('c'),
            'salesChannelId' => $order->getSalesChannelId(),
            'salesChannelName' => $order->getSalesChannel()?->getTranslation('name') ?? $order->getSalesChannel()?->getName(),
            'customerName' => $customer ? ($customer->getFirstName() . ' ' . $customer->getLastName()) : 'N/A',
            'customerEmail' => $customer ? $customer->getEmail() : '',
            'customerNumber' => $customer ? $customer->getCustomerNumber() : '',
            'customerId' => $customer ? $customer->getCustomerId() : null,
            'billingAddress' => $billingAddress,
            'shippingAddress' => $shippingAddress,
            'shippingMethod' => $shippingMethodName,
            'paymentMethod' => $paymentMethodName,
            'currency' => $currency,
            'items' => $items,
            'subtotal' => round($subtotal, 2),
            'taxAmount' => round($taxAmount, 2),
            'grandTotal' => round($order->getAmountTotal(), 2),
            'orderReference' => ($order->getCustomFields() ?? [])['ppobase_order_reference'] ?? null,
            'notes' => ($order->getCustomFields() ?? [])['ppobase_order_notes']
                ?? ($order->getInternalComment() ?: null),
            'shippingDate' => ($order->getCustomFields() ?? [])['ppobase_shipping_date'] ?? null,
        ];
    }

    /**
     * Generate a CSV export for an order.
     */
    public function generateOrderCsv(string $orderId, Context $context): string
    {
        $orderData = $this->getOrderForPrint($orderId, $context);
        if (empty($orderData)) {
            return '';
        }

        return $this->generateCsvFromOrderDataList([$orderData]);
    }

    private function csvRow(array $fields, string $delimiter = ',', string $enclosure = '"'): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $fields, $delimiter, $enclosure);
        rewind($stream);
        $csv = stream_get_contents($stream) ?: '';
        fclose($stream);

        return rtrim($csv, "\r\n");
    }

    private function getOrderCsvHeaderFields(): array
    {
        return [
            'Order Number',
            'Order Date',
            'Customer',
            'Email',
            'Currency',
            'Reference',
            'Notes',
            'Shipping Method',
            'Shipping Date',
            'Product',
            'SKU',
            'Quantity',
            'Unit Price',
            'Tax Rate',
            'Line Total',
            'Subtotal',
            'Tax Amount',
            'Grand Total',
        ];
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function orderDataToCsvRows(array $orderData): array
    {
        $base = [
            (string) ($orderData['orderNumber'] ?? ''),
            (string) ($orderData['orderDate'] ?? ''),
            (string) ($orderData['customerName'] ?? ''),
            (string) ($orderData['customerEmail'] ?? ''),
            (string) ($orderData['currency'] ?? ''),
            (string) ($orderData['orderReference'] ?? ''),
            (string) ($orderData['notes'] ?? ''),
            (string) ($orderData['shippingMethod'] ?? ''),
            (string) ($orderData['shippingDate'] ?? ''),
        ];

        $totals = [
            (string) ($orderData['subtotal'] ?? ''),
            (string) ($orderData['taxAmount'] ?? ''),
            (string) ($orderData['grandTotal'] ?? ''),
        ];

        $items = $orderData['items'] ?? [];
        if (!is_array($items) || count($items) === 0) {
            return [
                array_merge($base, ['', '', '', '', '', ''], $totals),
            ];
        }

        $rows = [];
        foreach ($items as $item) {
            $rows[] = array_merge($base, [
                (string) ($item['productName'] ?? ''),
                (string) ($item['productNumber'] ?? ''),
                (string) ($item['quantity'] ?? ''),
                (string) ($item['unitPrice'] ?? ''),
                (string) ($item['taxRate'] ?? ''),
                (string) ($item['totalPrice'] ?? ''),
            ], $totals);
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $ordersData
     */
    private function generateCsvFromOrderDataList(array $ordersData): string
    {
        // Excel-friendly CSV:
        // - UTF-8 BOM (for Excel on Windows)
        // - "sep=," hint so Excel uses comma even in locales where list-separator is ';'
        // - CRLF line endings
        $eol = "\r\n";
        $csv = "\xEF\xBB\xBF" . 'sep=,' . $eol;

        $csv .= $this->csvRow($this->getOrderCsvHeaderFields()) . $eol;

        foreach ($ordersData as $orderData) {
            foreach ($this->orderDataToCsvRows($orderData) as $row) {
                $csv .= $this->csvRow($row) . $eol;
            }
        }

        return $csv;
    }

    /**
     * Get recent manual orders from activity log.
     */
    public function getRecentManualOrders(Context $context, string $term = '', int $limit = 50, int $page = 1): array
    {
        $term = trim($term);
        if ($page < 1) {
            $page = 1;
        }
        if ($limit <= 0) {
            $limit = 50;
        }
        if ($limit > 250) {
            $limit = 250;
        }

        // Query orders with the ppobase_manual_order custom field
        $orderCriteria = new Criteria();
        $orderCriteria->addFilter(new EqualsFilter('customFields.ppobase_manual_order', 'yes'));
        $orderCriteria->addAssociation('orderCustomer');
        $orderCriteria->addAssociation('currency');
        $orderCriteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));
        $orderCriteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        $orderCriteria->setLimit($limit);
        $orderCriteria->setOffset(($page - 1) * $limit);

        if ($term !== '') {
            $orderCriteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new ContainsFilter('orderNumber', $term),
                new ContainsFilter('orderCustomer.firstName', $term),
                new ContainsFilter('orderCustomer.lastName', $term),
                new ContainsFilter('orderCustomer.email', $term),
                new ContainsFilter('customFields.ppobase_order_reference', $term),
                new ContainsFilter('customFields.ppobase_order_notes', $term),
            ]));
        }

        $result = $this->orderRepository->search($orderCriteria, $context);
        $total = $result->getTotal();

        $orders = [];
        foreach ($result->getEntities() as $order) {
            $customer = $order->getOrderCustomer();
            $orders[] = [
                'id' => $order->getId(),
                'orderId' => $order->getId(),
                'orderNumber' => $order->getOrderNumber(),
                'customerName' => $customer ? ($customer->getFirstName() . ' ' . $customer->getLastName()) : 'N/A',
                'customerEmail' => $customer ? $customer->getEmail() : '',
                'total' => $order->getAmountTotal(),
                'currency' => $order->getCurrency() ? $order->getCurrency()->getIsoCode() : 'EUR',
                'createdAt' => $order->getCreatedAt() ? $order->getCreatedAt()->format('c') : null,
                'orderReference' => ($order->getCustomFields() ?? [])['ppobase_order_reference'] ?? null,
            ];
        }

        return [
            'data' => $orders,
            'total' => $total,
        ];
    }

    private function formatOrderAddress($address): array
    {
        return [
            'firstName' => $address->getFirstName(),
            'lastName' => $address->getLastName(),
            'street' => $address->getStreet(),
            'zipcode' => $address->getZipcode(),
            'city' => $address->getCity(),
            'country' => $address->getCountry() ? ($address->getCountry()->getTranslation('name') ?? $address->getCountry()->getName()) : '',
            'company' => $address->getCompany(),
            'phoneNumber' => $address->getPhoneNumber(),
            'additionalAddressLine1' => $address->getAdditionalAddressLine1(),
        ];
    }

    private function generateCustomerNumber(Context $context): string
    {
        return 'MC-' . strtoupper(substr(Uuid::randomHex(), 0, 8));
    }
}
