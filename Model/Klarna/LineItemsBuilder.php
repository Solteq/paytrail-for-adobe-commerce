<?php

namespace Paytrail\PaymentService\Model\Klarna;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item\AbstractItem;

/**
 * Builds Klarna Web SDK compatible line item arrays (name/quantity/totalAmount) from a Magento quote.
 *
 * These line items are only used in responses sent back to the Klarna Web SDK running in the browser
 * (shippingaddresschange / shippingoptionselect events), they are not sent to Paytrail.
 */
class LineItemsBuilder
{
    /**
     * Build Klarna line items (products + shipping, if any) from the quote.
     *
     * Every line carries its actual discounted amount including tax (and Magento's discount tax
     * compensation), so the lines sum up to the amount returned by getAmount(). Any remaining difference
     * (per-line rounding, or totals not attributable to items/shipping such as store credit, gift cards
     * or third-party fees) is added as a final adjustment line.
     *
     * @param Quote $quote
     * @return array
     */
    public function build(Quote $quote): array
    {
        $lineItems = [];

        foreach ($quote->getAllVisibleItems() as $item) {
            $lineItems[] = $this->buildItemLine($item);
        }

        $shippingAddress = $quote->getShippingAddress();
        if (!$quote->isVirtual() && $shippingAddress) {
            $shippingTotal = $this->getShippingTotal($shippingAddress);
            if ($shippingTotal > 0) {
                $lineItems[] = [
                    'name' => $shippingAddress->getShippingDescription() ?: (string) __('Shipping'),
                    'quantity' => 1,
                    'totalAmount' => $this->toMinorUnits($shippingTotal),
                ];
            }
        }

        $difference = $this->getAmount($quote) - array_sum(array_column($lineItems, 'totalAmount'));
        if ($difference !== 0) {
            $lineItems[] = [
                'name' => (string) __('Adjustment'),
                'quantity' => 1,
                'totalAmount' => $difference,
            ];
        }

        return $lineItems;
    }

    /**
     * Build the line for a visible quote item.
     *
     * Klarna only accepts integer quantities. Rows with a decimal quantity (products sold in fractional
     * units) are sent as a single line priced at the full row total, with the actual quantity in the name,
     * instead of truncating the quantity.
     *
     * @param AbstractItem $item
     * @return array
     */
    private function buildItemLine(AbstractItem $item): array
    {
        $qty = (float) $item->getQty();
        $name = (string) $item->getName();
        $quantity = (int) $qty;

        if ($qty != $quantity) {
            $name = \sprintf('%s (%s)', $name, $this->formatQty($qty));
            $quantity = 1;
        }

        return [
            'name' => $name,
            'quantity' => $quantity,
            'totalAmount' => $this->toMinorUnits($this->getItemTotal($item)),
        ];
    }

    /**
     * Format a decimal quantity without trailing zeros (e.g. 1.5000 -> "1.5").
     *
     * @param float $qty
     * @return string
     */
    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
    }

    /**
     * Get the discounted row total including tax for a visible quote item.
     *
     * For items whose price is calculated from their children (e.g. dynamic-price bundles), tax and
     * discounts are applied to the child items, so the children are summed instead.
     *
     * @param AbstractItem $item
     * @return float
     */
    private function getItemTotal(AbstractItem $item): float
    {
        if ($item->getHasChildren() && $item->isChildrenCalculated()) {
            $total = 0.0;
            foreach ($item->getChildren() as $child) {
                $total += $this->getRowTotal($child);
            }

            return $total;
        }

        return $this->getRowTotal($item);
    }

    /**
     * Get a single item's row total after discount, including tax and discount tax compensation.
     *
     * @param AbstractItem $item
     * @return float
     */
    private function getRowTotal(AbstractItem $item): float
    {
        return (float) $item->getRowTotal()
            + (float) $item->getTaxAmount()
            + (float) $item->getDiscountTaxCompensationAmount()
            - (float) $item->getDiscountAmount();
    }

    /**
     * Get the shipping total after shipping discount, including tax and discount tax compensation.
     *
     * @param Address $shippingAddress
     * @return float
     */
    private function getShippingTotal(Address $shippingAddress): float
    {
        return (float) $shippingAddress->getShippingAmount()
            + (float) $shippingAddress->getShippingTaxAmount()
            + (float) $shippingAddress->getShippingDiscountTaxCompensationAmount()
            - (float) $shippingAddress->getShippingDiscountAmount();
    }

    /**
     * Convert an amount to minor currency units (cents).
     *
     * @param float $amount
     * @return int
     */
    private function toMinorUnits(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * Get the total amount of the quote in non-negative minor currency units (cents).
     *
     * @param Quote $quote
     * @return int
     */
    public function getAmount(Quote $quote): int
    {
        return $this->toMinorUnits((float) $quote->getGrandTotal());
    }
}
