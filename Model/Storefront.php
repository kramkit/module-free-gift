<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Catalog\Helper\ImageFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\Quote;

class Storefront
{
    public function __construct(
        private readonly Rewards $rewards,
        private readonly Preferences $preferences,
        private readonly CartRepositoryInterface $carts,
        private readonly PriceCurrencyInterface $currency,
        private readonly CartMutexInterface $mutex,
        private readonly ImageFactory $images,
        private readonly Insights $insights,
        private readonly Recommendations $recommendations
    ) {
    }

    public function offers(Quote $quote): array
    {
        $result = $cards = $amounts = [];
        $offers = $this->rewards->calculate($quote);
        $this->recommendations->prepare($quote, $offers);
        foreach ($offers as $offer) {
            $record = $offer['record'];
            $options = [];
            foreach ($offer['options'] as $sku => $option) {
                $entry = $offer['inventory'][$sku];
                $cards[$sku] ??= $this->optionDetails($quote, (string)$sku, $entry);
                $priceKey = (string)$option['price'];
                $amounts[$priceKey] ??= $this->money($quote, $option['price']);
                $options[] = $cards[$sku] + [
                    'full_discount' => $record['price_type'] === 'free' && $record['free_representation'] === 'discount',
                    'free' => $option['price'] <= 0, 'max' => $option['max'], 'price' => $amounts[$priceKey]
                ];
            }
            $result[] = [
                'id' => $offer['id'], 'token' => $offer['token'], 'title' => $record['title'],
                'description' => $record['description'], 'label' => $record['label'], 'mode' => $record['mode'],
                'eligible' => $offer['eligible'], 'limit' => $offer['limit'], 'selected' => $offer['selected'],
                'banner' => !empty($record['banner']['enabled']) ? $record['banner'] : null,
                'options' => $this->recommendations->rank($quote, $offer, $options),
                'progress' => $offer['progress'], 'metric' => $offer['metric'],
                'remaining_value' => $record['teaser'] ? $offer['remaining'] : 0,
                'remaining' => $offer['metric'] === 'amount' ? $this->money($quote, $offer['remaining'])
                    : (string)round($offer['remaining'], 4),
                'declined' => $offer['declined'], 'ends_at' => $record['countdown'] && $record['ends_at']
                    ? str_replace(' ', 'T', $record['ends_at']) . 'Z' : ''
            ];
        }
        $this->insights->record($quote, $result);
        return $result;
    }

    public function update(Quote $quote, int $id, string $token, string $action, array $items): array
    {
        if (!$quote->getId() || !$quote->getIsActive() || !in_array($action, ['save', 'reset', 'decline'], true)) {
            throw new LocalizedException(__('Open your active cart and try again.'));
        }
        return $this->mutex->execute((int)$quote->getId(), $this->saveChoice(...), [$quote, $id, $token, $action, $items]);
    }

    private function saveChoice(Quote $quote, int $id, string $token, string $action, array $items): array
    {
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $available = $this->rewards->calculate($quote);
        $offer = $available[$id] ?? null;
        if (!$offer || !$offer['eligible'] || !hash_equals($offer['token'], $token)) {
            throw new LocalizedException(__('The offer changed. Refresh your cart to see the latest options.'));
        }
        $choices = $this->preferences->read($quote);
        if ($action === 'decline') {
            $choices[$id] = ['declined' => true];
        } elseif ($action === 'reset') {
            unset($choices[$id]);
        } else {
            foreach ($items as $sku => $qty) {
                if (!is_int($qty) || $qty < 1 || $qty > ($offer['options'][$sku]['max'] ?? 0)) {
                    throw new LocalizedException(__('Select an available reward and check its quantity.'));
                }
            }
            if (array_sum($items) > $offer['limit']) {
                throw new LocalizedException(__('Your selection exceeds the available reward quantity.'));
            }
            $choices[$id] = ['items' => $items, 'token' => $token];
            $preview = $this->rewards->calculate($quote, null, $choices);
            if (($preview[$id]['selected'] ?? null) != $items) {
                throw new LocalizedException(__('These rewards cannot be combined. Choose a smaller selection.'));
            }
        }
        $this->preferences->write($quote, $choices);
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        if ($action === 'save') {
            $actual = [];
            foreach ($quote->getAllVisibleItems() as $item) {
                if ((int)$item->getData('kramkit_gift_id') === $id) {
                    $actual[(string)$item->getProduct()->getData('sku')] = (int)$item->getQty();
                }
            }
            if ($items != $actual) {
                throw new LocalizedException(__('Availability changed. Refresh your cart and choose again.'));
            }
        }
        $this->carts->save($quote);
        return $this->offers($quote);
    }

    private function optionDetails(Quote $quote, string $sku, array $entry): array
    {
        $product = $entry['product'];
        $link = $entry['parent'] ?? $product;
        $image = $product->getThumbnail() && $product->getThumbnail() !== 'no_selection' ? $product : $link;
        $details = '';
        $original = $this->money($quote, $entry['price']);
        if (isset($entry['bundle'])) {
            $contents = array_map(static fn ($part) => (string)__('%1 × %2', $part['qty'], $part['name']),
                $entry['bundle']['selections']);
            $details = (string)__('Includes %1', implode(', ', $contents));
        } elseif (isset($entry['card'])) {
            $details = (string)__('Gift card for your account, worth %1', $original);
        }
        return [
            'sku' => $sku, 'name' => (string)$product->getName(), 'details' => $details, 'original' => $original,
            'image' => $this->images->create()->init($image, 'cart_page_product_thumbnail')->getUrl(),
            'url' => $link->isVisibleInSiteVisibility() ? $link->getProductUrl() : ''
        ];
    }

    private function money(Quote $quote, float $base): string
    {
        return $this->currency->convertAndFormat($base, false, 2, $quote->getStore(), $quote->getQuoteCurrencyCode());
    }
}
