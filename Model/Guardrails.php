<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Quote\Model\Quote;

class Guardrails
{
    public function __construct(private readonly Insights $insights, private readonly Engine $engine)
    {
    }

    public function limits(Quote $quote, array $campaigns, array $inventory, array $context): array
    {
        $limited = array_filter($campaigns, static fn ($c) => $c['budget'] || $c['order_cap']);
        $totals = $this->insights->totals(array_keys($limited));
        $currency = $quote->getStore()->getBaseCurrencyCode();
        foreach ($campaigns as $id => &$campaign) {
            $usage = $totals[$id] ?? [];
            if (!$this->allows($campaign, $usage, $currency, 0.0)) {
                unset($campaigns[$id]);
                continue;
            }
            if (!$campaign['budget'] && !$campaign['min_margin']) {
                continue;
            }
            $remaining = $campaign['budget'] ? round($campaign['budget'] - ($usage['committed'] ?? 0), 4) : INF;
            $campaign['remaining_budget'] = $remaining;
            $options = in_array($campaign['trigger'], CampaignInput::DYNAMIC, true)
                ? $inventory : array_intersect_key($inventory, array_flip($campaign['gift_skus']));
            foreach ($options as $sku => $entry) {
                $promo = $this->engine->rewardPrice($campaign, $entry['price']);
                $saving = round($entry['price'] - $promo, 4);
                $max = $campaign['cap'];
                if ($saving > 0 && is_finite($remaining)) {
                    $max = min($max, (int)floor(($remaining + 0.000001) / $saving));
                }
                if ($campaign['min_margin']) {
                    $cost = $entry['product']->getData('cost');
                    if (!is_numeric($cost) || $cost < 0 || isset($entry['bundle']) || $context['cost'] === null) {
                        $max = 0;
                    } else {
                        $ratio = 1 - $campaign['min_margin'] / 100;
                        $room = $context['net'] * $ratio - $context['cost'];
                        $impact = $cost - $ratio * $promo;
                        if ($room < -0.000001) {
                            $max = 0;
                        } elseif ($impact > 0) {
                            $max = min($max, (int)floor(($room + 0.000001) / $impact));
                        }
                    }
                }
                $campaign['sku_limits'][$sku] = $max;
            }
        }
        unset($campaign);
        return $campaigns;
    }

    public function allows(array $campaign, array $usage, string $currency, float $saving): bool
    {
        if ($campaign['order_cap'] && ($usage['claimed'] ?? 0) >= $campaign['order_cap']) {
            return false;
        }
        if (!$campaign['budget']) {
            return true;
        }
        $used = (float)($usage['committed'] ?? 0);
        return $campaign['budget_currency'] === $currency && ($usage['currency'] ?? $currency) === $currency
            && $used < $campaign['budget'] && round($used + $saving, 4) <= $campaign['budget'];
    }

    /** Respect a combined choice across SKUs and the cost of other stacked rewards. */
    public function fits(array $offers, array $context): ?int
    {
        $net = $context['net'];
        $cost = $context['cost'];
        foreach ($offers as $id => $offer) {
            $saving = 0.0;
            foreach ($offer['selected'] as $sku => $qty) {
                $entry = $offer['inventory'][$sku];
                $price = $offer['options'][$sku]['price'];
                $saving += ($entry['price'] - $price) * $qty;
                $net += $price * $qty;
                $unitCost = $entry['product']->getData('cost');
                $cost = $cost !== null && is_numeric($unitCost) && $unitCost >= 0 && !isset($entry['bundle'])
                    ? $cost + $qty * $unitCost : null;
            }
            if (round($saving, 4) > ($offer['record']['remaining_budget'] ?? INF)) {
                return $id;
            }
        }
        foreach ($offers as $id => $offer) {
            $minimum = $offer['record']['min_margin'];
            if ($minimum && $offer['selected'] && !$this->meetsMargin($net, $cost, $minimum)) {
                return $id;
            }
        }
        return null;
    }

    public function meetsMargin(float $net, ?float $cost, float $minimum): bool
    {
        return $net > 0 && $cost !== null && $net * (1 - $minimum / 100) + 0.000001 >= $cost;
    }
}
