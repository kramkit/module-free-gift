<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Model;

final class Engine
{
    private const ROUNDING_TOLERANCE = 8 * PHP_FLOAT_EPSILON;

    public function evaluate(array $campaigns, array $context, array $inventory, array $choices = []): array
    {
        usort($campaigns, static fn (array $first, array $second): int => [
            (int) ($first['priority'] ?? 10), (int) $first['id'],
        ] <=> [
            (int) ($second['priority'] ?? 10), (int) $second['id'],
        ]);

        $offers = [];
        $claimedPools = [];
        $stock = [];
        foreach ($inventory as $entry) {
            foreach ($entry['stock_qty'] ?? [] as $sku => $available) {
                $stock[$sku] = min($stock[$sku] ?? $available, $available);
            }
        }
        foreach ($campaigns as $campaign) {
            $id = (int) $campaign['id'];
            $pool = $campaign['pool'] ?? '';
            if (isset($claimedPools[$pool]) || !$this->matchesContext($campaign, $context)) {
                continue;
            }

            $offer = $this->buildOffer($campaign, $context['lines'] ?? [], $inventory, $choices[$id] ?? [], $stock);
            if ($offer === null) {
                continue;
            }

            $offers[] = $offer;
            if (!$offer['eligible']) {
                continue;
            }

            foreach ($offer['selected'] as $sku => $quantity) {
                $inventory[$sku]['qty'] -= $quantity;
                $this->useStock($stock, $inventory[$sku]['stock'] ?? [], $quantity);
            }
            if ($pool !== '') {
                $claimedPools[$pool] = true;
            }
            if (!empty($campaign['stop'])) {
                break;
            }
        }

        return $offers;
    }

    private function matchesContext(array $campaign, array $context): bool
    {
        if (empty($campaign['enabled'])) {
            return false;
        }

        $now = $context['now'] ?? '';
        $starts = $campaign['starts_at'] ?? '';
        $ends = $campaign['ends_at'] ?? '';
        if (($starts !== '' || $ends !== '') && ($now === ''
            || ($starts !== '' && $now < $starts)
            || ($ends !== '' && $now > $ends))) {
            return false;
        }

        foreach ([
            'store_ids' => 'store_id',
            'group_ids' => 'group_id',
            'countries' => 'country',
            'shipping_methods' => 'shipping_method',
            'payment_methods' => 'payment_method',
        ] as $field => $contextKey) {
            if (!empty($campaign[$field]) && !in_array($context[$contextKey] ?? null, $campaign[$field], true)) {
                return false;
            }
        }

        $coupon = $campaign['coupon'] ?? '';
        $rule = (int) ($campaign['rule_id'] ?? 0);

        return ($coupon === '' || $coupon === ($context['coupon'] ?? ''))
            && ($rule === 0 || in_array($rule, $context['rule_ids'] ?? [], true));
    }

    private function buildOffer(array $campaign, array $lines, array $inventory, array $choice, array $stock): ?array
    {
        $groups = $this->qualifyingGroups($campaign, $lines);
        $quantity = (float) array_sum(array_column($groups, 'qty'));
        $amount = (float) array_sum(array_column($groups, 'amount'));
        $maxAmount = (float) ($campaign['max_amount'] ?? 0);
        if ($maxAmount > 0 && $this->below($maxAmount, $amount)) {
            return null;
        }

        $trigger = $campaign['trigger'] ?? 'cart';
        $threshold = $trigger === 'cart' ? 1.0 : (float) ($campaign['threshold'] ?? 1);
        $mode = $campaign['mode'] ?? 'auto';
        $units = (int) ($campaign['units'] ?? 1);
        $cap = (int) ($campaign['cap'] ?? 5);
        $perSkuCap = (int) ($campaign['per_sku_cap'] ?? 0);
        $minAmount = (float) ($campaign['min_amount'] ?? 0);
        $minQty = (float) ($campaign['min_qty'] ?? 0);
        $prices = $this->rewardCapacity($campaign, $trigger, $groups, $inventory, $cap, $perSkuCap, $stock);
        if ($prices === []) {
            return null;
        }

        $metric = match ($trigger) {
            'spend' => 'amount',
            'distinct' => 'distinct',
            default => 'quantity',
        };
        $position = match ($trigger) {
            'spend' => $amount,
            'distinct' => (float) count($groups),
            default => $quantity,
        };
        $steps = match ($trigger) {
            'cart' => (int) ($quantity > 0),
            'per_sku' => $this->groupSteps($groups, $threshold, $cap),
            default => $this->steps($position, $threshold, $cap),
        };
        $options = [];
        $limit = 0;
        $minAmountReached = !$this->below($amount, $minAmount);
        $minQtyReached = !$this->below($quantity, $minQty);
        if ($quantity > 0 && $minAmountReached && $minQtyReached) {
            $budget = (int) min($cap, $steps * $units);
            foreach ($prices as $sku => $option) {
                $maximum = $trigger === 'same'
                    ? (int) min($cap, $this->steps($groups[$sku]['qty'], $threshold, $cap) * $units)
                    : $budget;
                $maximum = min($maximum, $option['max']);
                if ($maximum > 0) {
                    $options[$sku] = ['price' => $option['price'], 'max' => $maximum];
                }
            }

            $capacity = (int) min($cap, array_sum(array_column($options, 'max')));
            $limit = $trigger === 'same' || $mode === 'all' ? $capacity : min($budget, $capacity);
        }

        $eligible = $limit > 0;
        if (!$eligible && empty($campaign['teaser'] ?? 1)) {
            return null;
        }

        $declined = (bool) ($choice['declined'] ?? false);
        $automatic = ($campaign['price_type'] ?? 'free') === 'free' && $mode !== 'choose';
        $selected = $declined ? [] : $this->select($options, $limit, $automatic, $choice['items'] ?? null,
            $inventory, $stock, $campaign['remaining_budget'] ?? INF);
        if (!$minAmountReached) {
            $metric = 'amount';
            $target = $trigger === 'spend' ? max($minAmount, $threshold) : $minAmount;
            [$progress, $remaining] = $this->progressTo($amount, $target);
        } elseif (!$minQtyReached) {
            $metric = 'quantity';
            $target = in_array($trigger, ['quantity', 'cheapest', 'most_expensive'], true)
                ? max($minQty, $threshold)
                : $minQty;
            [$progress, $remaining] = $this->progressTo($quantity, $target);
        } else {
            [$progress, $remaining] = $this->repeatProgress(
                $trigger,
                $position,
                $threshold,
                $groups,
                $prices,
                $options,
                $limit,
                $cap,
            );
            if ($eligible && $trigger === 'spend' && $maxAmount > 0 && $this->below($maxAmount, $amount + $remaining)) {
                [$progress, $remaining] = [1.0, 0.0];
            }
        }
        if (!$eligible) {
            $options = array_map(static fn (array $option): array => ['price' => $option['price'], 'max' => 0], $prices);
        }

        return [
            'id' => (int) $campaign['id'],
            'eligible' => $eligible,
            'limit' => $limit,
            'selected' => $selected,
            'options' => $options,
            'progress' => $progress,
            'remaining' => $remaining,
            'metric' => $metric,
            'declined' => $declined,
        ];
    }

    private function qualifyingGroups(array $campaign, array $lines): array
    {
        $includeSkus = $campaign['include_skus'] ?? [];
        $excludeSkus = $campaign['exclude_skus'] ?? [];
        $includeCategories = $campaign['category_ids'] ?? [];
        $excludeCategories = $campaign['exclude_category_ids'] ?? [];
        $groups = [];
        foreach ($lines as $line) {
            $sku = (string) $line['sku'];
            $parentSku = (string) ($line['parent_sku'] ?? $sku);
            $qty = (float) $line['qty'];
            $price = (float) $line['price'];
            $categories = $line['category_ids'] ?? [];
            if ($qty <= 0 || $price <= 0 || !is_finite($qty) || !is_finite($price)
                || ($includeSkus !== [] && !in_array($sku, $includeSkus, true) && !in_array($parentSku, $includeSkus, true))
                || in_array($sku, $excludeSkus, true) || in_array($parentSku, $excludeSkus, true)
                || ($includeCategories !== [] && !array_intersect($categories, $includeCategories))
                || array_intersect($categories, $excludeCategories)) {
                continue;
            }

            $group = $groups[$sku] ?? ['qty' => 0.0, 'amount' => 0.0, 'low' => $price, 'high' => $price];
            $group['qty'] += $qty;
            $group['amount'] += $price * $qty;
            $group['low'] = min($group['low'], $price);
            $group['high'] = max($group['high'], $price);
            $groups[$sku] = $group;
        }
        ksort($groups, SORT_STRING);

        return $groups;
    }

    private function rewardCapacity(
        array $campaign,
        string $trigger,
        array $groups,
        array $inventory,
        int $cap,
        int $perSkuCap,
        array $stock,
    ): array {
        $skus = match ($trigger) {
            'same' => array_keys($groups),
            'cheapest', 'most_expensive' => $this->extremeSku($groups, $trigger === 'cheapest'),
            default => $campaign['gift_skus'] ?? [],
        };

        $prices = [];
        foreach ($skus as $sku) {
            $product = $inventory[$sku] ?? null;
            if ($product === null
                || (!empty($product['bundle']['dynamic']) && ($campaign['price_type'] ?? 'free') !== 'free')) {
                continue;
            }
            $maximum = $this->stockLimit($stock, $product['stock'] ?? [], min(
                (int) $product['qty'],
                $cap,
                $perSkuCap > 0 ? $perSkuCap : $cap,
                (int) ($campaign['sku_limits'][$sku] ?? $cap),
            ));
            if ($maximum < 1) {
                continue;
            }

            $normalPrice = max(0.0, (float) $product['price']);
            $prices[$sku] = [
                'price' => $this->rewardPrice($campaign, $normalPrice),
                'max' => $maximum,
            ];
        }

        return $prices;
    }

    private function extremeSku(array $groups, bool $cheapest): array
    {
        $sku = null;
        $price = $cheapest ? INF : -INF;
        foreach ($groups as $candidate => $group) {
            $candidatePrice = $cheapest ? $group['low'] : $group['high'];
            if ($cheapest ? $candidatePrice < $price : $candidatePrice > $price) {
                $sku = $candidate;
                $price = $candidatePrice;
            }
        }

        return $sku === null ? [] : [$sku];
    }

    public function rewardPrice(array $campaign, float $normalPrice): float
    {
        $type = $campaign['price_type'] ?? 'free';
        if ($type === 'free') {
            return 0.0;
        }

        $value = (float) ($campaign['value'] ?? 0);
        $price = match ($type) {
            'fixed' => $value,
            'percent' => $normalPrice * (1 - $value / 100),
            'amount' => $normalPrice - $value,
            default => $normalPrice,
        };

        return min($normalPrice, max(0.0, (float) ($campaign['floor'] ?? 0), $price));
    }

    private function select(
        array $options,
        int $limit,
        bool $automatic,
        ?array $requested,
        array $inventory,
        array $stock,
        float $remaining,
    ): array {
        $selected = [];
        foreach ($options as $sku => $option) {
            $quantity = $requested === null
                ? ($automatic ? $option['max'] : 0)
                : (int) ($requested[$sku] ?? 0);
            $components = $inventory[$sku]['stock'] ?? [];
            $quantity = $this->stockLimit($stock, $components, min($quantity, $option['max'], $limit));
            $saving = max(0.0, $inventory[$sku]['price'] - $option['price']);
            if ($saving > 0 && is_finite($remaining)) {
                $quantity = min($quantity, (int)floor(($remaining + 0.000001) / $saving));
            }
            if ($quantity > 0) {
                $remaining -= $quantity * $saving;
                $selected[$sku] = $quantity;
                $limit -= $quantity;
                $this->useStock($stock, $components, $quantity);
            }
        }

        return $selected;
    }

    private function stockLimit(array $stock, array $components, int $limit): int
    {
        foreach ($components as $sku => $units) {
            $limit = min($limit, (int)floor(($stock[$sku] ?? 0) / $units));
        }
        return $limit;
    }

    private function useStock(array &$stock, array $components, int $qty): void
    {
        foreach ($components as $sku => $units) {
            $stock[$sku] -= $units * $qty;
        }
    }

    private function repeatProgress(
        string $trigger,
        float $position,
        float $threshold,
        array $groups,
        array $prices,
        array $options,
        int $limit,
        int $cap,
    ): array {
        $capacity = min($cap, array_sum(array_column($prices, 'max')));
        if ($limit > 0 && ($trigger === 'cart' || $limit >= $capacity)) {
            return [1.0, 0.0];
        }
        if ($trigger === 'cart') {
            return [0.0, 1.0];
        }

        if ($trigger === 'same' || $trigger === 'per_sku') {
            $position = 0.0;
            foreach ($groups as $sku => $group) {
                if ($trigger === 'same' && ($prices[$sku]['max'] ?? 0) <= ($options[$sku]['max'] ?? 0)) {
                    continue;
                }

                $position = max($position, $this->stepProgress($group['qty'], $threshold));
            }
        } else {
            $position = $this->stepProgress($position, $threshold);
        }

        return $this->progressTo($position, $threshold);
    }

    private function progressTo(float $position, float $target): array
    {
        return [min(1.0, $position / $target), max(0.0, $target - $position)];
    }

    private function groupSteps(array $groups, float $threshold, int $cap): int
    {
        $steps = 0;
        foreach ($groups as $group) {
            $steps += $this->steps($group['qty'], $threshold, $cap - $steps);
            if ($steps >= $cap) {
                break;
            }
        }

        return $steps;
    }

    private function steps(float $position, float $threshold, int $cap): int
    {
        $ratio = $position / $threshold;

        return (int) min($cap, floor($ratio + max(1.0, $ratio) * self::ROUNDING_TOLERANCE));
    }

    private function stepProgress(float $position, float $threshold): float
    {
        $remainder = fmod($position, $threshold);
        $tolerance = max($position, $threshold) * self::ROUNDING_TOLERANCE;

        return $remainder <= $tolerance || $threshold - $remainder <= $tolerance ? 0.0 : $remainder;
    }

    private function below(float $position, float $target): bool
    {
        return $position < $target && $target - $position > $target * self::ROUNDING_TOLERANCE;
    }
}
