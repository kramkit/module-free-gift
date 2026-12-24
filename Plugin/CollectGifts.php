<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Model\Reconciler;
use KramKit\FreeGift\Model\Rewards;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\TotalsCollector;

class CollectGifts
{
    private bool $busy = false;

    public function __construct(private readonly Rewards $rewards, private readonly Reconciler $reconciler)
    {
    }

    public function aroundCollect(TotalsCollector $subject, callable $proceed, Quote $quote)
    {
        if ($this->busy) {
            return $proceed($quote);
        }
        $this->busy = true;
        try {
            $campaigns = $this->rewards->active($quote);
            $gifts = array_filter($quote->getAllVisibleItems(), static fn ($item) =>
                $item->getData('kramkit_gift_id') || $item->getOptionByCode('kramkit_gift'));
            if ($campaigns || $gifts || $quote->getData('kramkit_gift_choices')) {
                foreach ($campaigns as $record) {
                    if (!$quote->getIsMultiShipping() && ($record['rule_id'] || $record['coupon'] !== '' || $record['min_margin'])) {
                        // Resolve Magento rule usage, coupon validity and item conditions on paid items only.
                        foreach ($gifts as $item) {
                            $item->isDeleted(true);
                            foreach ($item->getChildren() as $child) {
                                $child->isDeleted(true);
                            }
                        }
                        try {
                            $this->reconciler->refreshAddresses($quote);
                            $quote->getShippingAddress()->setCollectShippingRates(false);
                            $proceed($quote);
                        } finally {
                            foreach ($gifts as $item) {
                                $item->isDeleted(false);
                                foreach ($item->getChildren() as $child) {
                                    $child->isDeleted(false);
                                }
                            }
                            $this->reconciler->refreshAddresses($quote);
                            $quote->getShippingAddress()->setCollectShippingRates(true);
                        }
                        break;
                    }
                }
                $this->reconciler->apply($quote, $this->rewards->calculate($quote, $campaigns));
            }
            return $proceed($quote);
        } finally {
            $this->busy = false;
        }
    }
}
