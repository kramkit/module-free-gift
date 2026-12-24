<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Tax\Model\Config as TaxConfig;

class FullDiscount
{
    public const OPTION = 'kramkit_gift_pricing';

    public function __construct(private readonly TaxConfig $tax)
    {
    }

    /** The bundle parent has no charge when its components carry the price. */
    public static function unitPrice(array $target): float
    {
        return $target['full_discount'] && empty($target['bundle']['dynamic'])
            ? (float)$target['price'] : (float)$target['promo'];
    }

    /** Clear values cached by the tax subtotal collector when a quote changes representation. */
    public static function resetCalculation(AbstractItem $item): void
    {
        $item->setTaxCalculationPrice(null)->setBaseTaxCalculationPrice(null)
            ->setDiscountAmount(0.0)->setBaseDiscountAmount(0.0)->setDiscountPercent(0);
    }

    public static function marked(AbstractItem $item): bool
    {
        $root = $item->getParentItem() ?: $item;
        $id = (int)$root->getData('kramkit_gift_id');
        return $id > 0 && $root->getNoDiscount() && $item->getNoDiscount()
            && (int)$root->getOptionByCode('kramkit_gift')?->getValue() === $id
            && $root->getOptionByCode(self::OPTION)?->getValue() === 'discount';
    }

    /** The tax collector can replace a tax-inclusive custom price with its net amount. */
    public static function hasPrice(AbstractItem $item, float $price, bool $fullDiscount): bool
    {
        return $item->hasCustomPrice() && $item->getOriginalCustomPrice() !== null
            && abs((float)$item->getOriginalCustomPrice() - $price) < 0.0001
            && (abs((float)$item->getCustomPrice() - $price) < 0.0001
                || ($fullDiscount && $item->getPriceInclTax() !== null
                    && abs((float)$item->getPriceInclTax() - $price) < 0.0001));
    }

    /** Use the rounded row, including the parent quantity. */
    public function amounts(AbstractItem $item): array
    {
        $store = $item->getQuote()->getStore();
        // Tax after discounts removes the gift's tax. Only inclusive catalog prices carry compensation.
        // Using a gross discount on an exclusive row here would also reduce the paid merchandise total.
        $inclusive = $this->tax->applyTaxAfterDiscount($store)
            ? $this->tax->priceIncludesTax($store) : $this->tax->discountTax($store);
        $display = $inclusive ? $item->getRowTotalInclTax() : null;
        $base = $inclusive ? $item->getBaseRowTotalInclTax() : null;
        return [max(0.0, (float)($display ?? $item->getRowTotal())),
            max(0.0, (float)($base ?? $item->getBaseRowTotal()))];
    }

    public function matches(AbstractItem $item, OrderItem $line, bool $discount): bool
    {
        if (self::marked($item) !== $discount) {
            return false;
        }
        // The dynamic parent mirrors the component subtotal. Its children own the monetary discount.
        $components = $item->getChildren() && $item->isChildrenCalculated();
        [$display, $base] = $discount && !$components ? $this->amounts($item) : [0.0, 0.0];
        if ($discount && !$components && $this->tax->applyTaxAfterDiscount($item->getQuote()->getStore())) {
            $net = $item->getRowTotal() + $item->getTaxAmount() + $item->getDiscountTaxCompensationAmount();
            $baseNet = $item->getBaseRowTotal() + $item->getBaseTaxAmount() + $item->getBaseDiscountTaxCompensationAmount();
            if (abs($display - $net) > 0.0001 || abs($base - $baseNet) > 0.0001) {
                return false;
            }
        }
        return abs((float)$line->getRowTotal() - (float)$item->getRowTotal()) < 0.0001
            && abs((float)$line->getBaseRowTotal() - (float)$item->getBaseRowTotal()) < 0.0001
            && abs((float)$line->getDiscountAmount() - $display) < 0.0001
            && abs((float)$line->getBaseDiscountAmount() - $base) < 0.0001
            && abs((float)$item->getDiscountAmount() - $display) < 0.0001
            && abs((float)$item->getBaseDiscountAmount() - $base) < 0.0001
            && (!$discount || ((float)$line->getDiscountPercent() === 100.0
                && (float)$item->getDiscountPercent() === 100.0));
    }
}
