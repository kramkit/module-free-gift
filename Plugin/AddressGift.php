<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Model\FullDiscount;
use Magento\Quote\Model\Quote\Address\Item as Part;
use Magento\Quote\Model\Quote\Item;

class AddressGift
{
    public function afterImportQuoteItem(Part $subject, Part $result, Item $quoteItem): Part
    {
        if (!$quoteItem->getData('kramkit_gift_id') && !$quoteItem->getParentItem()?->getData('kramkit_gift_id')) {
            return $result;
        }
        foreach (['kramkit_gift_id', 'kramkit_gift_base_price', 'kramkit_gift_free_shipping',
            'free_shipping', 'no_discount', 'base_cost'] as $key) {
            $result->setData($key, $quoteItem->getData($key));
        }
        FullDiscount::resetCalculation($result);
        $result->setCustomPrice($quoteItem->getCustomPrice())
            ->setOriginalCustomPrice($quoteItem->getOriginalCustomPrice());
        return $result;
    }
}
