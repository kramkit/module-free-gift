<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\Exception\LocalizedException;

final class CampaignInput
{
    public const DYNAMIC = ['same', 'cheapest', 'most_expensive'];

    public function __construct(private readonly Conditions $conditions)
    {
    }

    public function normalize(array $input): array
    {
        $data = [];
        foreach (['name' => 160, 'title' => 160, 'label' => 60, 'description' => 1200, 'pool' => 64, 'coupon' => 255] as $key => $length) {
            $data[$key] = $this->text($input[$key] ?? '', $length);
        }
        if ($data['name'] === '') {
            throw new LocalizedException(__('Enter a campaign name.'));
        }
        if ($data['title'] === '') {
            $data['title'] = (string)__('Your reward');
        }
        foreach (['enabled', 'stop', 'free_shipping', 'teaser', 'countdown'] as $field) {
            $data[$field] = (int)$this->number($input[$field] ?? (int)in_array($field, ['teaser', 'free_shipping'], true), 0, 1, true);
        }
        foreach (['priority' => 10, 'rule_id' => 0, 'per_sku_cap' => 0, 'units' => 1, 'cap' => 5] as $field => $default) {
            $low = in_array($field, ['units', 'cap'], true) ? 1 : 0;
            $high = match ($field) {
                'priority' => 999999, 'rule_id' => 4294967295, default => 1000
            };
            $data[$field] = (int)$this->number($input[$field] ?? $default, $low, $high, true);
        }
        foreach ([
            'trigger' => ['cart', 'spend', 'quantity', 'per_sku', 'distinct', ...self::DYNAMIC],
            'mode' => ['auto', 'choose', 'all'],
            'price_type' => ['free', 'fixed', 'percent', 'amount'],
            'free_representation' => ['zero', 'discount'],
            'recommendation' => ['off', 'cart', 'history']
        ] as $field => $values) {
            $data[$field] = $input[$field] ?? $values[0];
            if (!in_array($data[$field], $values, true)) {
                throw new LocalizedException(__('Select a supported trigger, delivery mode, price type and free gift display.'));
            }
        }
        if ($data['price_type'] !== 'free') {
            $data['free_representation'] = 'zero';
        }
        $data['threshold'] = $data['trigger'] === 'cart' ? 1 :
            $this->number($input['threshold'] ?? 1, $data['trigger'] === 'spend' ? 0.0001 : 1, 999999999, $data['trigger'] !== 'spend');
        foreach (['min_amount', 'max_amount', 'min_qty', 'value', 'floor'] as $field) {
            $data[$field] = $this->number($input[$field] ?? 0, 0, 999999999);
        }
        if ($data['max_amount'] && $data['min_amount'] > $data['max_amount']) {
            throw new LocalizedException(__('The maximum qualifying subtotal must cover the minimum.'));
        }
        if ($data['price_type'] !== 'free' && ($data['value'] <= 0 ||
            ($data['price_type'] === 'percent' && $data['value'] > 100))) {
            throw new LocalizedException(__('Use a positive promotional value. Percentages cannot exceed 100.'));
        }
        foreach (['starts_at', 'ends_at'] as $field) {
            $date = str_replace('T', ' ', $this->text($input[$field] ?? '', 19));
            if (strlen($date) === 16) {
                $date .= ':00';
            }
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));
            if ($date !== '' && (!$parsed || $parsed->format('Y-m-d H:i:s') !== $date)) {
                throw new LocalizedException(__('Enter a valid UTC date and time.'));
            }
            $data[$field] = $date;
        }
        if ($data['ends_at'] !== '' && $data['ends_at'] <= $data['starts_at']) {
            throw new LocalizedException(__('Set the end after the start of the campaign.'));
        }
        foreach (['store_ids', 'group_ids', 'category_ids', 'exclude_category_ids'] as $key) {
            $data[$key] = $this->ids($input[$key] ?? [], $key === 'group_ids' ? 0 : 1);
        }
        foreach (['gift_skus', 'include_skus', 'exclude_skus', 'countries', 'shipping_methods', 'payment_methods'] as $key) {
            $data[$key] = $this->tokens($input[$key] ?? [], $key === 'gift_skus' ? 100 : 500);
        }
        $data['countries'] = array_map('strtoupper', $data['countries']);
        foreach ($data['countries'] as $code) {
            if (!preg_match('/^[A-Z]{2}$/D', $code)) {
                throw new LocalizedException(__('Use two-letter country codes, for example DE or FR.'));
            }
        }
        if (in_array($data['trigger'], self::DYNAMIC, true)) {
            $data['gift_skus'] = [];
        } elseif (!$data['gift_skus']) {
            throw new LocalizedException(__('Add at least one gift SKU.'));
        }
        $data['conditions'] = $this->conditions->normalize($input['conditions'] ?? []);
        $data['experiment'] = strtolower($this->text($input['experiment'] ?? '', 48));
        if ($data['experiment'] !== '' && !preg_match('/^[a-z0-9_-]+$/D', $data['experiment'])) {
            throw new LocalizedException(__('Use letters A-Z, digits, hyphens or underscores for the experiment key.'));
        }
        $data['variant'] = $data['experiment'] === '' ? 'A' : ($input['variant'] ?? '');
        if (!in_array($data['variant'], ['A', 'B'], true)) {
            throw new LocalizedException(__('Choose experiment variant A or B.'));
        }
        $data['allocation'] = $data['experiment'] === '' ? 50 : (int)$this->number($input['allocation'] ?? 50, 1, 99, true);
        $data['budget'] = $this->number($input['budget'] ?? 0, 0, 999999999);
        $data['order_cap'] = (int)$this->number($input['order_cap'] ?? 0, 0, 999999999, true);
        $data['min_margin'] = $this->number($input['min_margin'] ?? 0, 0, 100);
        $banner = is_array($input['banner'] ?? null) ? $input['banner'] : [];
        $data['banner'] = [];
        foreach (['enabled' => 0, 'cart' => 1, 'checkout' => 1, 'product' => 0, 'category' => 0, 'image' => 0] as $key => $default) {
            $data['banner'][$key] = (int)$this->number($banner[$key] ?? $default, 0, 1, true);
        }
        if ($data['banner']['enabled'] && !array_filter(array_intersect_key($data['banner'],
            array_flip(['cart', 'checkout', 'product', 'category'])))) {
            throw new LocalizedException(__('Select at least one placement for the promotional banner.'));
        }
        foreach (['palette' => ['rose', 'ocean', 'forest', 'midnight'], 'layout' => ['split', 'centered']] as $key => $values) {
            $value = $banner[$key] ?? $values[0];
            if (!in_array($value, $values, true)) {
                throw new LocalizedException(__('Select a supported banner style.'));
            }
            $data['banner'][$key] = $value;
        }
        foreach (['eyebrow' => 60, 'headline' => 120, 'body' => 240, 'cta' => 60] as $key => $limit) {
            $data['banner'][$key] = $this->text($banner[$key] ?? '', $limit);
        }
        return $data;
    }

    public function ids(mixed $value, int $min = 1): array
    {
        return array_map(fn ($id) => (int)$this->number($id, $min, 4294967295, true), $this->tokens($value, 500));
    }

    private function tokens(mixed $value, int $max): array
    {
        $list = is_array($value) ? $value : preg_split('/[,\r\n]+/', $this->text($value, 65535));
        $result = [];
        foreach ($list as $entry) {
            $token = $this->text($entry, 128);
            if ($token !== '') {
                $result[] = $token;
            }
        }
        if (count($result) > $max) {
            throw new LocalizedException(__('Enter at most %1 values in each list.', $max));
        }
        return array_values(array_unique($result));
    }

    private function number(mixed $value, float $min, float $max, bool $integer = false): float
    {
        $value = $value === '' ? 0 : $value;
        if (!is_numeric($value) || !is_finite((float)$value) || $value < $min || $value > $max
            || ($integer && floor((float)$value) !== (float)$value)) {
            throw new LocalizedException($integer
                ? __('Enter a whole number from %1 to %2.', $min, $max)
                : __('Enter a number from %1 to %2.', $min, $max));
        }
        return round((float)$value, 4);
    }

    private function text(mixed $value, int $max): string
    {
        if (!is_scalar($value) || !mb_check_encoding((string)$value, 'UTF-8') || mb_strlen((string)$value) > $max
            || str_contains((string)$value, "\0")) {
            throw new LocalizedException(__('Use plain text with up to %1 characters.', $max));
        }
        return trim((string)$value);
    }
}
