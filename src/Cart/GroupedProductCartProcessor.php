<?php declare(strict_types=1);

namespace PPOBase\Cart;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Runs after ProductCartProcessor and forces validated grouped child line items to €0.
 */
class GroupedProductCartProcessor implements CartProcessorInterface
{
    public function process(
        CartDataCollection  $data,
        Cart                $original,
        Cart                $toCalculate,
        SalesChannelContext $context,
        CartBehavior        $behavior
    ): void {
        foreach ($toCalculate->getLineItems()->getElements() as $lineItem) {
            if (!($lineItem->getPayload()['ppobase_grouped_child'] ?? false)) {
                continue;
            }

            // Keep the calculated price and its definition aligned for checkout.
            $quantity = $lineItem->getQuantity();
            $taxRules = $lineItem->getPrice()?->getTaxRules()
                ?? $lineItem->getPriceDefinition()?->getTaxRules()
                ?? new TaxRuleCollection();

            $lineItem->setStackable(true);
            $lineItem->setRemovable(false);
            $lineItem->setPriceDefinition(new QuantityPriceDefinition(0.0, $taxRules, $quantity));
            $lineItem->setPrice(new CalculatedPrice(
                0.0,
                0.0,
                new CalculatedTaxCollection(),
                $taxRules,
                $quantity
            ));
        }
    }
}
