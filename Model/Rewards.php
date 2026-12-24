<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Quote\Model\Quote;

class Rewards
{
    public function __construct(
        private readonly Config $config,
        private readonly CampaignRepository $repository,
        private readonly GiftCatalog $catalog,
        private readonly Preferences $preferences,
        private readonly Engine $engine,
        private readonly Guardrails $guardrails,
        private readonly Conditions $conditions,
        private readonly Experiment $experiment,
        private readonly Audience $audience
    ) {
    }

    public function active(Quote $quote): array
    {
        $storeId = (int)$quote->getStoreId();
        if (!$storeId || !$this->config->enabled($storeId)) {
            return [];
        }
        $now = gmdate('Y-m-d H:i:s');
        return array_filter($this->repository->all(true), fn (array $c): bool =>
            (!$c['store_ids'] || in_array($storeId, $c['store_ids'], true))
            && (!$c['group_ids'] || in_array((int)$quote->getCustomerGroupId(), $c['group_ids'], true))
            && $this->experiment->accepts($quote, $c)
            && $c['starts_at'] <= $now && (!$c['ends_at'] || $c['ends_at'] >= $now)
        );
    }

    public function calculate(Quote $quote, ?array $campaigns = null, ?array $choices = null, ?Quote\Address $address = null): array
    {
        $campaigns ??= $this->active($quote);
        if (!$campaigns) {
            return [];
        }
        $context = $this->context($quote, (bool)array_filter($campaigns, static fn (array $c): bool =>
            $c['category_ids'] || $c['exclude_category_ids'] || $c['conditions']), $address);
        $advanced = array_filter($campaigns, static fn ($c) => $c['conditions']);
        if ($advanced) {
            foreach ($advanced as $index => $campaign) {
                try {
                    $advanced[$index]['conditions'] = $this->audience->validate($campaign['conditions']);
                } catch (\Magento\Framework\Exception\LocalizedException) {
                    unset($advanced[$index], $campaigns[$index]);
                }
            }
            $context = $this->audience->context($quote, $advanced, $context, true);
            $campaigns = array_filter($campaigns, fn ($c) => $this->conditions->matches($c['conditions'], $context));
        }
        $reserved = [];
        foreach ($quote->getAllItems() as $item) {
            if ($item->getData('kramkit_gift_id') || $item->getHasChildren()
                || $item->getParentItem()?->getData('kramkit_gift_id')) {
                continue;
            }
            $sku = (string)$item->getProduct()->getData('sku');
            $reserved[$sku] = ($reserved[$sku] ?? 0) + $item->getTotalQty();
        }
        [$campaigns, $inventory] = $this->catalog->resolve($campaigns, $context, $reserved);
        $campaigns = $this->guardrails->limits($quote, array_column($campaigns, null, 'id'), $inventory, $context);
        $choices ??= $this->preferences->read($quote);
        // Any change to a paid offer invalidates the previously accepted terms.
        // Releasing that stock can also change the options of lower priority offers.
        do {
            $retry = false;
            $result = [];
            foreach ($this->engine->evaluate($campaigns, $context, $inventory, $choices) as $offer) {
                $id = $offer['id'];
                $record = $campaigns[$id];
                $token = $this->preferences->token($quote, $record, $offer, $inventory);
                if ($record['price_type'] !== 'free' && $offer['selected']
                    && ($choices[$id]['token'] ?? '') !== $token) {
                    unset($choices[$id]);
                    $retry = true;
                    break;
                }
                $result[$id] = $offer + [
                    'record' => $record, 'token' => $token,
                    'inventory' => array_intersect_key($inventory, $offer['options'])
                ];
            }
            if (!$retry && ($invalid = $this->guardrails->fits($result, $context)) !== null) {
                unset($campaigns[$invalid]);
                $retry = true;
            }
        } while ($retry);
        return $result;
    }

    private function context(Quote $quote, bool $categories, ?Quote\Address $address): array
    {
        $lines = $rules = $assigned = [];
        $cost = $net = 0.0;
        if ($address) {
            foreach ($address->getAllItems() as $part) {
                $assigned[$part->getQuoteItemId()] = $part;
            }
        }
        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item->getData('kramkit_gift_id') || $item->getOptionByCode('kramkit_gift')) {
                continue;
            }
            $product = $item->getProduct();
            if (!$product || (int)$product->getStatus() !== 1) {
                continue;
            }
            $part = $address ? ($assigned[$item->getId()] ?? null) : $item;
            if (!$part) {
                continue;
            }
            $qty = (float)$part->getQty();
            $price = $item->hasCustomPrice() ? (float)$item->getBaseCalculationPrice()
                : (float)$product->getFinalPrice($qty);
            $net += $price * $qty - (float)$part->getBaseDiscountAmount();
            $unitCost = $item->getBaseCost() ?? $product->getData('cost');
            $cost = $cost !== null && is_numeric($unitCost) && $unitCost >= 0 && $product->getTypeId() !== 'bundle'
                ? $cost + $qty * $unitCost : null;
            $variant = null;
            $sku = (string)$product->getData('sku');
            if ($product->getTypeId() === 'configurable' && $item->getChildren()) {
                $variant = $item->getChildren()[0]->getProduct();
                $sku = (string)$variant->getData('sku');
            }
            $lines[] = ['sku' => $sku, 'parent_sku' => (string)$product->getData('sku'),
                'price' => $price, 'qty' => $qty,
                'product_id' => (int)$item->getProductId(), 'variant_id' => (int)$variant?->getId(),
                'category_ids' => $categories ? array_map('intval', $product->getCategoryIds()) : []];
            foreach (explode(',', (string)$part->getAppliedRuleIds()) as $rule) {
                if ((int)$rule > 0) {
                    $rules[] = (int)$rule;
                }
            }
        }
        $address ??= $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        return [
            'net' => $net, 'cost' => $cost, 'website_id' => (int)$quote->getStore()->getWebsiteId(),
            'customer_id' => $quote->getCustomerIsGuest() ? 0 : (int)$quote->getCustomerId(),
            'base_currency' => $quote->getStore()->getBaseCurrencyCode(),
            'quote_currency' => (string)$quote->getQuoteCurrencyCode(),
            'store_id' => (int)$quote->getStoreId(), 'group_id' => (int)$quote->getCustomerGroupId(),
            'country' => (string)$address->getCountryId(), 'shipping_method' => (string)$address->getShippingMethod(),
            'payment_method' => (string)$quote->getPayment()->getMethod(), 'coupon' => (string)$quote->getCouponCode(),
            'now' => gmdate('Y-m-d H:i:s'), 'rule_ids' => array_unique($rules), 'lines' => $lines
        ];
    }
}
