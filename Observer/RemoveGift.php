<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Observer;

use KramKit\FreeGift\Model\Preferences;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class RemoveGift implements ObserverInterface
{
    public function __construct(private readonly Preferences $preferences)
    {
    }

    public function execute(Observer $observer): void
    {
        $item = $observer->getEvent()->getQuoteItem();
        $id = (int)$item->getData('kramkit_gift_id');
        if ($id) {
            $this->preferences->decline($item->getQuote(), $id);
        }
    }
}
