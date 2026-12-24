<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\CatalogInventory\Helper\Data as InventoryData;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Psr\Log\LoggerInterface;

class Reconciler
{
    public function __construct(
        private readonly PriceCurrencyInterface $currency,
        private readonly Preferences $preferences,
        private readonly Json $json,
        private readonly LoggerInterface $logger,
        private readonly BundleConfiguration $bundles,
        private readonly GiftCard $cards
    ) {
    }

    public function apply(Quote $quote, array $offers): void
    {
        $expected = $this->lines($offers);
        $shippingChanged = false;
        $preferences = $this->preferences->read($quote);
        foreach ($preferences as $id => $choice) {
            if (!empty($choice['declined'])) {
                continue;
            }
            if (empty($offers[$id]['eligible'])) {
                unset($preferences[$id]);
            } elseif (isset($choice['token'])) {
                if ($offers[$id]['record']['price_type'] !== 'free' && $choice['token'] !== $offers[$id]['token']) {
                    unset($preferences[$id]);
                } else {
                    $preferences[$id]['items'] = $offers[$id]['selected'];
                }
            }
        }
        $this->preferences->write($quote, $preferences);
        $increases = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            $id = (int)$item->getData('kramkit_gift_id');
            $marker = $item->getOptionByCode('kramkit_gift');
            if (!$id && !$marker) {
                continue;
            }
            $sku = (string)$item->getProduct()->getData('sku');
            $target = $expected[$id][$sku] ?? null;
            if (!$target || !$marker || (int)$marker->getValue() !== $id
                || (int)$item->getProductId() !== (int)$target['product']->getId()
                || (isset($target['card']) && !$this->cards->matches($item, $target['card']))
                || (isset($target['bundle']) && !$this->bundles->matches($item, $target['bundle']))) {
                $this->removeTree($item);
                $shippingChanged = true;
                continue;
            }
            $shippingChanged = $shippingChanged || (float)$item->getQty() !== (float)$target['qty']
                || (bool)$item->getFreeShipping() !== $target['free_shipping'];
            if ($target['qty'] > (float)$item->getQty()) {
                $increases[] = [$item, $target];
            } else {
                $this->setTerms($item, $target);
            }
            unset($expected[$id][$sku]);
        }
        foreach ($increases as [$item, $target]) {
            $this->setTerms($item, $target);
        }
        foreach ($expected as $id => $targets) {
            foreach ($targets as $sku => $target) {
                $product = clone $target['product'];
                $product->setCustomOptions([]);
                $product->addCustomOption('kramkit_gift', (string)$id);
                $bundle = $target['bundle'] ?? null;
                $hadError = (bool)$quote->getHasError();
                try {
                    $request = $bundle ? $this->bundles->request($bundle, (int)$target['qty']) : $target['qty'];
                    if (isset($target['card'])) {
                        $request = new \Magento\Framework\DataObject(['qty' => $target['qty']] + $target['card']['request']);
                    }
                    $added = $quote->addProduct($product, $request);
                    if (!$added instanceof Item) {
                        $this->logger->notice('Gift is unavailable.', ['sku' => $sku, 'reason' => (string)$added]);
                        continue;
                    }
                    if ((int)$added->getOptionByCode('kramkit_gift')?->getValue() !== $id) {
                        throw new \LogicException('The gift must be an independent cart line.');
                    }
                    $shippingChanged = true;
                    if (isset($target['card']) && !$this->cards->matches($added, $target['card'])) {
                        $this->removeTree($added);
                        continue;
                    }
                    if ($bundle && (!$this->bundles->matches($added, $bundle)
                        || (float)$added->getQty() !== (float)$target['qty'])) {
                        $this->removeTree($added);
                        continue;
                    }
                    $added->setData('kramkit_gift_id', $id);
                    $this->setTerms($added, $target);
                } catch (LocalizedException $error) {
                    if ($bundle || isset($target['card'])) {
                        foreach ($quote->getAllVisibleItems() as $item) {
                            if ((int)$item->getOptionByCode('kramkit_gift')?->getValue() === $id
                                && (int)$item->getProductId() === (int)$product->getId()) {
                                $this->removeTree($item);
                            }
                        }
                        if (!$hadError) {
                            $this->clearStockErrors($quote);
                        }
                        $shippingChanged = true;
                    }
                    $this->logger->notice('Gift is unavailable.', ['sku' => $sku, 'reason' => $error->getMessage()]);
                }
            }
        }
        if ($shippingChanged) {
            $quote->getShippingAddress()->setCollectShippingRates(true);
        }
        $this->refreshAddresses($quote);
    }

    public function refreshAddresses(Quote $quote): void
    {
        foreach ($quote->getAllAddresses() as $address) {
            if ($quote->getIsMultiShipping()) {
                foreach ($address->getItemsCollection() as $part) {
                    $source = $quote->getItemById($part->getQuoteItemId());
                    if ($source && ($source->getData('kramkit_gift_id') || $source->getParentItem()?->getData('kramkit_gift_id'))) {
                        if ($source->isDeleted()) {
                            $part->isDeleted(true);
                        } elseif (!$part->isDeleted()) {
                            $part->importQuoteItem($source);
                        }
                    }
                }
            }
            $address->unsetData('cached_items_all')->unsetData('item_qty');
        }
    }

    public function lines(array $offers): array
    {
        $result = [];
        foreach ($offers as $id => $offer) {
            foreach ($offer['selected'] as $sku => $qty) {
                $result[$id][$sku] = $offer['inventory'][$sku] + [
                    'full_discount' => $offer['record']['price_type'] === 'free'
                        && ($offer['record']['free_representation'] ?? 'zero') === 'discount',
                    'promo' => $offer['options'][$sku]['price'], 'label' => $offer['record']['label'],
                    'free_shipping' => (bool)$offer['record']['free_shipping']
                ];
                $result[$id][$sku]['qty'] = $qty;
            }
        }
        return $result;
    }

    public function quotePrice(Quote $quote, float $base): float
    {
        return $this->currency->convertAndRound($base, $quote->getStore(), $quote->getQuoteCurrencyCode());
    }

    private function removeTree(Item $item): void
    {
        foreach ([$item, ...$item->getChildren()] as $row) {
            $row->isDeleted(true);
            // The quote resource can still save changed options after deleting their parent.
            foreach ($row->getOptions() as $option) {
                $option->isDeleted(true);
            }
        }
    }

    private function clearStockErrors(Quote $quote): void
    {
        foreach ([InventoryData::ERROR_QTY, InventoryData::ERROR_QTY_INCREMENTS] as $code) {
            $quote->removeErrorInfosByParams('', ['origin' => 'cataloginventory', 'code' => $code]);
        }
    }

    private function setTerms(Item $item, array $target): void
    {
        if ((float)$item->getQty() !== (float)$target['qty']) {
            $quote = $item->getQuote();
            $hadError = (bool)$quote->getHasError();
            try {
                $item->setQty($target['qty']);
            } catch (LocalizedException $error) {
                if (!isset($target['bundle'])) {
                    throw $error;
                }
                $this->logger->notice('Gift quantity is unavailable.', ['reason' => $error->getMessage()]);
                $this->removeTree($item);
            }
            if (isset($target['bundle']) && ($item->isDeleted() || $item->getHasError()
                || (float)$item->getQty() !== (float)$target['qty']
                || !$this->bundles->matches($item, $target['bundle']))) {
                $this->removeTree($item);
                if (!$hadError) {
                    $this->clearStockErrors($quote);
                }
                return;
            }
        }
        FullDiscount::resetCalculation($item);
        $price = $this->quotePrice($item->getQuote(), FullDiscount::unitPrice($target));
        $label = $target['label'] ?: (string)($target['promo'] > 0 ? __('Reward') : __('Free gift'));
        if ($target['full_discount']) {
            $label = (string)__('%1 · 100% off', $label);
        }
        $item->addOption(['code' => FullDiscount::OPTION, 'value' => $target['full_discount'] ? 'discount' : 'regular']);
        $item->setData('kramkit_gift_base_price', $target['price'])
            ->setCustomPrice($price)->setOriginalCustomPrice($price)
            ->setNoDiscount(true)->setData('kramkit_gift_free_shipping', $target['free_shipping'])
            ->setFreeShipping($target['free_shipping']);
        if (isset($target['bundle'])) {
            foreach ($item->getChildren() as $child) {
                FullDiscount::resetCalculation($child);
                $child->setNoDiscount(true)->setFreeShipping($target['free_shipping']);
                if ($target['bundle']['dynamic']) {
                    // Magento prices dynamic components separately.
                    $override = $target['full_discount'] ? null : 0.0;
                    $child->setCustomPrice($override)->setOriginalCustomPrice($override);
                }
            }
        }
        $item->addOption(['code' => 'additional_options', 'value' => $this->json->serialize([
            ['label' => (string)__('Promotion'), 'value' => $label]
        ])]);
    }
}
