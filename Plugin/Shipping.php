<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Model\Rewards;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\FreeShippingInterface;

class Shipping
{
    public function __construct(private readonly Rewards $rewards)
    {
    }

    /**
     * Native shipping rules reset no-discount rows. Restore only the campaign's
     * per-item flag before Magento calculates free weight and invokes carriers.
     */
    public function afterIsFreeShipping(FreeShippingInterface $subject, $result, Quote $quote, $items)
    {
        $campaigns = null;
        foreach ($items as $item) {
            $id = (int)$item->getData('kramkit_gift_id');
            if (!$id || !$item->getOptionByCode('kramkit_gift')) {
                continue;
            }
            $free = $item->getData('kramkit_gift_free_shipping');
            if ($free === null) {
                $campaigns ??= array_column($this->rewards->active($quote), null, 'id');
                $free = $campaigns[$id]['free_shipping'] ?? false;
            }
            if ($free) {
                $item->setFreeShipping(true);
                foreach ($item->getChildren() as $child) {
                    $child->setFreeShipping(true);
                }
            }
        }
        return $result;
    }
}
