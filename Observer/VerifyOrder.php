<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Observer;

use KramKit\FreeGift\Model\BundleConfiguration;
use KramKit\FreeGift\Model\Deliveries;
use KramKit\FreeGift\Model\FullDiscount;
use KramKit\FreeGift\Model\Reconciler;
use KramKit\FreeGift\Model\Rewards;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;

class VerifyOrder implements ObserverInterface
{
    public function __construct(
        private readonly Rewards $rewards,
        private readonly Reconciler $reconciler,
        private readonly BundleConfiguration $bundles,
        private readonly Deliveries $deliveries,
        private readonly FullDiscount $pricing,
        private readonly \KramKit\FreeGift\Model\GiftCard $cards
    ) {
    }

    public function execute(Observer $observer): void
    {
        $quote = $observer->getEvent()->getQuote();
        $order = $observer->getEvent()->getOrder();
        $offers = $this->rewards->calculate($quote);
        $expected = $this->reconciler->lines($offers);
        $address = $observer->getEvent()->getAddress();
        if ($address && $expected) {
            $expected = $this->deliveries->allocation($quote, $address, $expected);
        }
        $review = __('Your gift offer changed. Review your cart and try again.');
        $revisions = $children = [];
        $giftDiscount = $baseGiftDiscount = 0.0;
        foreach ($order->getAllItems() as $line) {
            $id = (int)$line->getData('kramkit_gift_id');
            $source = $quote->getItemById($line->getQuoteItemId());
            if (!$id) {
                if ($source && ($source->getData('kramkit_gift_id') || $source->getOptionByCode('kramkit_gift'))) {
                    throw new LocalizedException($review);
                }
                continue;
            }
            if (!$source || (int)$source->getData('kramkit_gift_id') !== $id || $line->getParentItem()) {
                throw new LocalizedException($review);
            }
            $sku = (string)$source->getProduct()->getData('sku');
            $target = $expected[$id][$sku] ?? null;
            if (!$target || (int)$line->getProductId() !== (int)$target['product']->getId()
                || (float)$line->getQtyOrdered() !== (float)$target['qty']
                || !$this->pricing->matches($target['part'] ?? $source, $line, $target['full_discount'])
                || abs((float)$line->getData('kramkit_gift_base_price') - $target['price']) > 0.0001) {
                throw new LocalizedException($review);
            }
            $giftDiscount += (float)$line->getDiscountAmount();
            $baseGiftDiscount += (float)$line->getBaseDiscountAmount();
            $price = $this->reconciler->quotePrice($quote, FullDiscount::unitPrice($target));
            if (!$source->getNoDiscount() || !FullDiscount::hasPrice($source, $price, $target['full_discount'])
                || (int)$source->getOptionByCode('kramkit_gift')?->getValue() !== $id
                || ($price === 0.0 && !($target['full_discount'] && !empty($target['bundle']['dynamic']))
                    && abs((float)$line->getBaseRowTotal()) > 0.0001)) {
                throw new LocalizedException($review);
            }
            if (isset($target['card']) && !$this->cards->matches($source, $target['card'])) {
                throw new LocalizedException($review);
            }
            if (isset($target['bundle'])) {
                if (!$this->bundles->matches($source, $target['bundle'])
                    || !$this->bundles->hasPricing($source, $target['bundle'], $price, $target['full_discount'])) {
                    throw new LocalizedException($review);
                }
                foreach ($source->getChildren() as $child) {
                    $part = $address ? $address->getItemByQuoteItemId($child->getId()) : $child;
                    if (!$part) {
                        throw new LocalizedException($review);
                    }
                    $children[$child->getId()] = [$line, $child->getProductId(), $child->getQty() * $target['qty'],
                        $part, $target['full_discount'] && $target['bundle']['dynamic']];
                }
            }
            $revisions[$id] = $offers[$id]['record']['revision'];
            unset($expected[$id][$sku]);
        }
        foreach ($order->getAllItems() as $line) {
            $ref = $line->getQuoteItemId();
            if (!isset($children[$ref]) && !$line->getParentItem()?->getData('kramkit_gift_id')) {
                continue;
            }
            if (!isset($children[$ref]) || $line->getParentItem() !== $children[$ref][0]
                || (int)$line->getProductId() !== (int)$children[$ref][1]
                || (float)$line->getQtyOrdered() !== (float)$children[$ref][2]
                || (!$children[$ref][4] && ((float)$line->getBaseRowTotal() !== 0.0
                    || (float)$line->getDiscountAmount() !== 0.0 || (float)$line->getBaseDiscountAmount() !== 0.0))
                || ($children[$ref][4] && !$this->pricing->matches($children[$ref][3], $line, true))) {
                throw new LocalizedException($review);
            }
            $giftDiscount += (float)$line->getDiscountAmount();
            $baseGiftDiscount += (float)$line->getBaseDiscountAmount();
            unset($children[$ref]);
        }
        if (array_filter($expected) || $children
            || ($giftDiscount > 0 && -(float)$order->getDiscountAmount() + 0.0001 < $giftDiscount)
            || ($baseGiftDiscount > 0 && -(float)$order->getBaseDiscountAmount() + 0.0001 < $baseGiftDiscount)) {
            throw new LocalizedException($review);
        }
        $order->setData('kramkit_gift_revisions', $revisions);
    }
}
