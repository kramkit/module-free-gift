<?php
declare(strict_types=1);

namespace Magento\Framework\Exception {
    class LocalizedException extends \Exception {}
}
namespace {
    use KramKit\FreeGift\Model\Conditions;
    use KramKit\FreeGift\Model\Engine;

    function __(string $message): string { return $message; }
    require __DIR__ . '/../Model/Conditions.php';
    require __DIR__ . '/../Model/Engine.php';

    $iterations = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 10000]]) : 200;
    if ($iterations === false) { throw new \InvalidArgumentException('Iterations must be an integer from 10 to 10000.'); }
    $warmup = 20;
    $engine = new Engine();
    $conditions = new Conditions();
    $context = ['now' => '2026-03-20 11:15:00', 'store_id' => 1, 'group_id' => 2, 'country' => 'US',
        'subtotal' => '200.00', 'quantity' => '10', 'skus' => ['paid-1', 'paid-2', 'paid-3', 'paid-4', 'paid-5'],
        'categories' => ['10', '20'], 'lines' => []];
    foreach ($context['skus'] as $sku) {
        $context['lines'][] = ['sku' => $sku, 'parent_sku' => $sku, 'qty' => 2, 'price' => 20, 'category_ids' => [10, 20]];
    }
    $fixture = static function (int $count): array {
        $campaigns = $stock = $choices = [];
        for ($i = 1; $i <= $count; $i++) {
            $sku = 'gift-' . $i;
            $type = $i % 4;
            $campaigns[] = [
                'id' => $i, 'enabled' => 1, 'priority' => 10, 'gift_skus' => [$sku], 'units' => 1, 'cap' => 3,
                'trigger' => $type === 2 ? 'spend' : 'cart', 'threshold' => $type === 2 ? 1000 : 1,
                'mode' => $type === 1 ? 'choose' : 'auto', 'price_type' => $type === 3 ? 'fixed' : 'free', 'value' => 2,
                'conditions' => ['match' => 'all', 'groups' => [
                    ['match' => 'all', 'rules' => [
                        ['field' => 'subtotal', 'operator' => 'gte', 'value' => $i % 5 === 0 ? '500' : '100'],
                        ['field' => 'skus', 'operator' => 'in', 'value' => 'paid-1,paid-9'],
                    ]],
                    ['match' => 'any', 'rules' => [
                        ['field' => 'quantity', 'operator' => 'gte', 'value' => '10'],
                        ['field' => 'categories', 'operator' => 'in', 'value' => '99'],
                    ]],
                ]],
            ];
            $stock[$sku] = ['qty' => 5, 'price' => 8.0];
            if ($type === 1) { $choices[$i] = ['items' => [$sku => 1]]; }
        }
        return [$campaigns, $stock, $choices];
    };
    $percentile = static function (array $samples, float $percent): float {
        sort($samples, SORT_NUMERIC);
        return $samples[(int)ceil(count($samples) * $percent) - 1];
    };
    foreach ([10, 100] as $count) {
        [$campaigns, $inventory, $choices] = $fixture($count);
        $conditionTimes = $engineTimes = $combinedTimes = [];
        $baseline = memory_get_usage(true);
        for ($run = -$warmup; $run < $iterations; $run++) {
            $start = hrtime(true);
            $eligible = [];
            foreach ($campaigns as $campaign) {
                if ($conditions->matches($campaign['conditions'], $context)) { $eligible[] = $campaign; }
            }
            $afterConditions = hrtime(true);
            $offers = $engine->evaluate($eligible, $context, $inventory, $choices);
            $finish = hrtime(true);
            if ($run >= 0) {
                $conditionTimes[] = ($afterConditions - $start) / 1e6;
                $engineTimes[] = ($finish - $afterConditions) / 1e6;
                $combinedTimes[] = ($finish - $start) / 1e6;
            }
            if (count($offers) !== $count - intdiv($count, 5)) { throw new \RuntimeException('Unexpected offer count'); }
            $seen = [];
            foreach ($offers as $offer) {
                if (($offer['id'] % 5) === 0 || isset($seen[$offer['id']])) { throw new \RuntimeException('Unexpected or duplicate campaign'); }
                $seen[$offer['id']] = true;
                $id = $offer['id']; $type = $id % 4; $expected = $type === 2 ? false : true;
                if ($offer['eligible'] !== $expected) { throw new \RuntimeException('Unexpected eligibility for campaign ' . $id); }
                $selection = ($type === 0 || $type === 1) ? ['gift-' . $id => 1] : [];
                if ($offer['selected'] !== $selection) { throw new \RuntimeException('Unexpected selection for campaign ' . $id); }
                if ($type === 2 && ($offer['remaining'] !== 800.0 || $offer['metric'] !== 'amount')) {
                    throw new \RuntimeException('Unexpected threshold progress for campaign ' . $id);
                }
                if ($type === 3 && $offer['options']['gift-' . $id]['price'] !== 2.0) {
                    throw new \RuntimeException('Unexpected paid offer price for campaign ' . $id);
                }
            }
        }
        printf("%d campaigns, %d timed iterations, %d warmup\n", $count, $iterations, $warmup);
        foreach (['conditions' => $conditionTimes, 'engine' => $engineTimes, 'combined' => $combinedTimes] as $label => $samples) {
            printf("  %-10s p50 %.3f ms  p95 %.3f ms  p99 %.3f ms\n", $label, $percentile($samples, .50), $percentile($samples, .95), $percentile($samples, .99));
        }
        printf("  PHP allocated memory: baseline %.2f MiB, process peak %.2f MiB\n", $baseline / 1048576, memory_get_peak_usage(true) / 1048576);
    }
}
