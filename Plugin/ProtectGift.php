<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;

class ProtectGift
{
    /** A normal reconfiguration would rebuild a gift as a full-price purchase. */
    public function beforeUpdateItem(Quote $quote, $itemId, $buyRequest, $params = null): void
    {
        $item = $quote->getItemById($itemId);
        if ($item && $item->getData('kramkit_gift_id')) {
            throw new LocalizedException(__('Change your gift in the gift selection panel in your cart.'));
        }
    }
}
