<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Model\FullDiscount;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\SalesRule\Api\Data\DiscountDataInterfaceFactory;
use Magento\SalesRule\Api\Data\RuleDiscountInterface;
use Magento\SalesRule\Api\Data\RuleDiscountInterfaceFactory;
use Magento\SalesRule\Model\Quote\Discount;
use Magento\SalesRule\Model\Validator;

class ApplyGiftDiscount
{
    private const DESCRIPTION = 'kramkit_free_gift';

    public function __construct(
        private readonly FullDiscount $pricing,
        private readonly Validator $validator,
        private readonly DiscountDataInterfaceFactory $amountFactory,
        private readonly RuleDiscountInterfaceFactory $discountFactory
    ) {
    }

    /** SalesRule resets all addresses on each pass. Preserve discounts on other shipments. */
    public function aroundCollect(
        Discount $subject,
        callable $proceed,
        Quote $quote,
        ShippingAssignmentInterface $assignment,
        Total $total
    ) {
        $address = $assignment->getShipping()->getAddress();
        $descriptions = (array)$address->getDiscountDescriptionArray();
        if (isset($descriptions[self::DESCRIPTION])) {
            unset($descriptions[self::DESCRIPTION]);
            $address->setDiscountDescriptionArray($descriptions);
        }
        $preserve = $shipments = [];
        if ($quote->getIsMultiShipping()) {
            foreach ($quote->getAllAddresses() as $other) {
                if ($other === $address || $other->isDeleted()) {
                    continue;
                }
                $hasReward = false;
                foreach ($other->getItemsCollection() as $part) {
                    if (!$part->isDeleted() && FullDiscount::marked($part) && (float)$part->getDiscountPercent() === 100.0) {
                        $hasReward = true;
                        $preserve[] = [$part, $part->getDiscountAmount(), $part->getBaseDiscountAmount(),
                            $part->getExtensionAttributes()?->getDiscounts()];
                    }
                }
                if ($hasReward) {
                    $shipments[] = [$other, $other->getBaseDiscountAmount(), $other->getDiscountAmount()];
                }
            }
        }
        $result = $proceed($quote, $assignment, $total);
        foreach ($shipments as [$other, $base, $amount]) {
            $other->setBaseDiscountAmount($base)->setDiscountAmount($amount);
        }
        foreach ($preserve as [$part, $amount, $base, $breakdown]) {
            $part->setDiscountAmount($amount)->setBaseDiscountAmount($base)->setDiscountPercent(100);
            $part->getExtensionAttributes()?->setDiscounts($breakdown);
        }

        // Ordinary rules have finished. Gift rows retain no_discount to exclude stacking.
        $sum = $baseSum = 0.0;
        foreach ($assignment->getItems() as $item) {
            if ($item->getParentItem() || $item->isDeleted() || !FullDiscount::marked($item)) {
                continue;
            }
            $dynamic = $item->getChildren() && $item->isChildrenCalculated();
            $display = $base = 0.0;
            foreach ($dynamic ? $item->getChildren() : [$item] as $row) {
                [$amount, $baseAmount] = $this->apply($row);
                $display += $amount;
                $base += $baseAmount;
            }
            if ($dynamic) {
                // A bundle's API breakdown is displayed on the parent. Its children own the monetary rows.
                $item->setDiscountPercent(100);
                $item->getExtensionAttributes()?->setDiscounts([$this->breakdown($display, $base)]);
            }
            $sum += $display;
            $baseSum += $base;
        }
        if ($sum <= 0 && $baseSum <= 0) {
            return $result;
        }
        $total->addTotalAmount('discount', -$sum)->addBaseTotalAmount('discount', -$baseSum);
        $total->setSubtotalWithDiscount($total->getSubtotal() + $total->getDiscountAmount())
            ->setBaseSubtotalWithDiscount($total->getBaseSubtotal() + $total->getBaseDiscountAmount());
        $address->setDiscountAmount($total->getDiscountAmount())->setBaseDiscountAmount($total->getBaseDiscountAmount())
            ->setSubtotalWithDiscount($total->getSubtotalWithDiscount())
            ->setBaseSubtotalWithDiscount($total->getBaseSubtotalWithDiscount());
        $descriptions = (array)$address->getDiscountDescriptionArray();
        $descriptions[self::DESCRIPTION] = (string)__('Free gift · 100% off');
        $address->setDiscountDescriptionArray($descriptions);
        $this->validator->prepareDescription($address);
        $total->setDiscountDescription($address->getDiscountDescription());
        $extension = $address->getExtensionAttributes();
        if ($extension) {
            $discounts = $extension->getDiscounts() ?? [];
            $discounts[] = $this->breakdown($sum, $baseSum);
            $extension->setDiscounts($discounts);
        }
        return $result;
    }

    private function apply(AbstractItem $row): array
    {
        [$display, $base] = $this->pricing->amounts($row);
        $row->setDiscountPercent(100)->setDiscountAmount($display)->setBaseDiscountAmount($base);
        if ($row->getExtensionAttributes()) {
            $row->getExtensionAttributes()->setDiscounts([$this->breakdown($display, $base)]);
        }
        return [$display, $base];
    }

    private function breakdown(float $display, float $base): RuleDiscountInterface
    {
        $amount = $this->amountFactory->create(['data' => [
            'amount' => $display, 'base_amount' => $base,
            'original_amount' => $display, 'base_original_amount' => $base
        ]]);
        return $this->discountFactory->create(['data' => [
            'discount' => $amount, 'rule' => (string)__('Free gift · 100% off'), 'rule_id' => 0
        ]]);
    }
}
