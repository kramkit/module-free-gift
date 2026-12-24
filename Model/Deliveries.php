<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;

class Deliveries
{
    public function __construct(private readonly Rewards $rewards)
    {
    }

    /** Each separately payable shipment must earn what it receives. */
    public function allocation(Quote $quote, Address $destination, array $expected): array
    {
        $message = __('Check your gift quantities and ship each gift with the products that qualify for it.');
        $remaining = $expected;
        $allocated = $counts = [];
        $local = $this->rewards->calculate($quote, null, null, $destination);
        foreach ($quote->getAllAddresses() as $address) {
            if ($address->isDeleted()) {
                continue;
            }
            foreach ($address->getItemsCollection() as $part) {
                if ($part->isDeleted()) {
                    continue;
                }
                $source = $quote->getItemById($part->getQuoteItemId());
                $id = $source ? (int)$source->getData('kramkit_gift_id') : 0;
                if (!$id) {
                    continue;
                }
                $sku = (string)$source->getProduct()->getData('sku');
                $qty = (int)$part->getQty();
                if ($qty <= 0 || (float)$qty !== (float)$part->getQty()
                    || $qty > ($remaining[$id][$sku]['qty'] ?? 0)) {
                    throw new LocalizedException($message);
                }
                $remaining[$id][$sku]['qty'] -= $qty;
                if ($address !== $destination) {
                    continue;
                }
                $counts[$id] = ($counts[$id] ?? 0) + $qty;
                if (isset($allocated[$id][$sku]) || empty($local[$id]['eligible'])
                    || $counts[$id] > $local[$id]['limit'] || $qty > ($local[$id]['options'][$sku]['max'] ?? 0)
                    || (int)$part->getData('kramkit_gift_id') !== $id || !$part->getNoDiscount()
                    || !$part->hasCustomPrice() || (float)$part->getCustomPrice() !== (float)$source->getCustomPrice()) {
                    throw new LocalizedException($message);
                }
                $allocated[$id][$sku] = ['qty' => $qty, 'part' => $part] + $expected[$id][$sku];
            }
        }
        foreach ($remaining as $targets) {
            if (array_sum(array_column($targets, 'qty'))) {
                throw new LocalizedException($message);
            }
        }
        return $allocated;
    }
}
