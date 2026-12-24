<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\Exception\LocalizedException;

class Preview
{
    public function __construct(
        private readonly CampaignInput $input,
        private readonly GiftCatalog $catalog,
        private readonly Engine $engine,
        private readonly Conditions $conditions
    ) {
    }

    public function simulate(array $form, array $sample): array
    {
        $record = ['enabled' => 1, 'id' => 1, 'starts_at' => '', 'ends_at' => '', 'teaser' => 1]
            + $this->input->normalize($form);
        $sku = trim((string)($sample['sku'] ?? ''));
        $price = (float)($sample['price'] ?? 0);
        $qty = (float)($sample['qty'] ?? 0);
        if ($sku === '' || !is_finite($price) || !is_finite($qty) || $qty <= 0 || $price <= 0 || empty($sample['store_id'])) {
            throw new LocalizedException(__('Enter a store view, sample SKU, positive quantity and base unit price.'));
        }
        $context = [
            'store_id' => (int)$sample['store_id'], 'group_id' => (int)($sample['group_id'] ?? 0),
            'coupon' => $record['coupon'], 'rule_ids' => [$record['rule_id']], 'country' => strtoupper(trim((string)($sample['country'] ?? ''))) ?: ($record['countries'][0] ?? ''),
            'shipping_method' => $record['shipping_methods'][0] ?? '', 'payment_method' => $record['payment_methods'][0] ?? '',
            'lines' => [['sku' => $sku, 'price' => $price, 'qty' => $qty,
                'category_ids' => $this->input->ids($sample['category_ids'] ?? [])]]
        ];
        $context += ['subtotal' => round($price * $qty, 4), 'quantity' => $qty, 'distinct' => 1,
            'skus' => [$sku], 'categories' => $context['lines'][0]['category_ids']];
        if ($context['country'] !== '') {
            $context['countries'] = [$context['country']];
        }
        foreach (['orders', 'spend', 'account_days', 'days_since_order'] as $field) {
            if (is_numeric($sample[$field] ?? null)) {
                $context[$field] = $sample[$field];
            }
        }
        foreach (['purchased_skus', 'purchased_categories'] as $field) {
            if (trim((string)($sample[$field] ?? '')) !== '' || isset($context['orders'])) {
                $context[$field] = preg_split('/[,\r\n]+/', (string)($sample[$field] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                $context[$field] = array_map('trim', $context[$field]);
            }
        }
        foreach (preg_split('/[\r\n]+/', (string)($sample['attributes'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (str_contains($entry, '=')) {
                [$code, $values] = explode('=', $entry, 2);
                $context['attributes'][trim($code)] = array_map('trim', explode(',', $values));
            }
        }
        if (!$this->conditions->matches($record['conditions'], $context)) {
            return [];
        }
        [$campaigns, $inventory] = $this->catalog->resolve([$record], $context, [$sku => $qty]);
        $offer = $this->engine->evaluate($campaigns, $context, $inventory)[0] ?? [];
        if ($record['free_representation'] === 'discount') {
            foreach (array_keys($offer['options'] ?? []) as $rewardSku) {
                $offer['options'][$rewardSku]['full_discount_amount'] = $inventory[$rewardSku]['price'];
            }
        }
        return $offer;
    }
}
