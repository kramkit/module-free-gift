<?php

declare(strict_types=1);

use KramKit\FreeGift\Model\Engine;

require_once __DIR__ . '/../Model/Engine.php';

$checks = 0;
function checkEngineResult(mixed $expected, mixed $actual, string $message): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . "\nExpected " . var_export($expected, true) . "\nReceived " . var_export($actual, true)
        );
    }
}

$engine = new Engine();
$campaign = static fn (array $fields = []): array => array_replace([
    'id' => 1,
    'enabled' => 1,
    'gift_skus' => ['sample', 'pouch'],
], $fields);
$line = static fn (string $sku, float $qty, float $price, array $categories = []): array => [
    'sku' => $sku, 'qty' => $qty, 'price' => $price, 'category_ids' => $categories,
];
$context = static fn (array $lines, array $fields = []): array => array_replace([
    'now' => '2026-03-20 11:15:00',
    'store_id' => 2,
    'group_id' => 3,
    'coupon' => 'SPRING',
    'rule_ids' => [14, 19],
    'country' => 'PT',
    'shipping_method' => 'flatrate_flatrate',
    'payment_method' => 'checkmo',
    'lines' => $lines,
], $fields);
$inventory = [
    'sample' => ['qty' => 7, 'price' => 10.0],
    'pouch' => ['qty' => 7, 'price' => 4.0],
    '茶' => ['qty' => 4, 'price' => 12.0],
    'coffee' => ['qty' => 4, 'price' => 25.0],
    '123' => ['qty' => 4, 'price' => 10.0],
];
$paid = $context([$line('茶', 1, 12, [22])]);
$evaluate = static fn (array $fields = [], ?array $cart = null, array $choices = [], ?array $stock = null): array =>
    $engine->evaluate([$campaign($fields)], $cart ?? $paid, $stock ?? $inventory, $choices);

checkEngineResult([[
    'id' => 1,
    'eligible' => true,
    'limit' => 1,
    'selected' => ['sample' => 1],
    'options' => ['sample' => ['price' => 0.0, 'max' => 1], 'pouch' => ['price' => 0.0, 'max' => 1]],
    'progress' => 1.0,
    'remaining' => 0.0,
    'metric' => 'quantity',
    'declined' => false,
]], $evaluate(), 'A cart trigger awards once and chooses the first configured gift');
checkEngineResult(['sample' => 1], $evaluate(['threshold' => 10])[0]['selected'], 'Cart ignores a repeat threshold');

$gates = [
    'starts_at' => $paid['now'], 'ends_at' => $paid['now'], 'store_ids' => [2], 'group_ids' => [3],
    'coupon' => 'SPRING', 'rule_id' => 19, 'countries' => ['PT'],
    'shipping_methods' => ['flatrate_flatrate'], 'payment_methods' => ['checkmo'],
];
checkEngineResult(true, $evaluate($gates)[0]['eligible'], 'Matching gates accept the exact boundary time');
foreach ([
    'store_id' => 1, 'group_id' => 0, 'coupon' => 'spring', 'rule_ids' => [14], 'country' => '',
    'shipping_method' => 'other', 'payment_method' => '', 'now' => '2026-03-20 11:15:01',
] as $field => $mismatch) {
    $cart = array_replace($paid, [$field => $mismatch, 'lines' => []]);
    checkEngineResult([], $evaluate($gates, $cart), 'Teasers respect the ' . $field . ' gate');
}
checkEngineResult([], $evaluate($gates, array_replace($paid, ['now' => '2026-03-20 11:14:59'])), 'Future offers remain hidden');
checkEngineResult([], $evaluate(['enabled' => 0]), 'Disabled offers remain hidden');
checkEngineResult([], $evaluate(['teaser' => 0], $context([])), 'Teasers can be disabled');
checkEngineResult([], $evaluate([], $paid, [], []), 'Unavailable campaigns remain hidden');

$preview = $evaluate(['trigger' => 'spend', 'threshold' => 24, 'price_type' => 'fixed', 'value' => 2])[0];
checkEngineResult(false, $preview['eligible'], 'A paid award stays locked below its spend threshold');
checkEngineResult(['sample' => ['price' => 2.0, 'max' => 0], 'pouch' => ['price' => 2.0, 'max' => 0]], $preview['options'], 'Visible teasers include priced previews with zero selectable stock');
checkEngineResult([], $preview['selected'], 'Teasers never allocate stock');
checkEngineResult(['amount', 0.5, 12.0], [$preview['metric'], $preview['progress'], $preview['remaining']], 'Spend teaser progress reports the remaining amount');
$empty = $evaluate(['min_qty' => 3], $context([$line('invalid', 2, 0), $line('invalid', 0, 20)]))[0];
checkEngineResult([false, 'quantity', 0.0, 3.0], [$empty['eligible'], $empty['metric'], $empty['progress'], $empty['remaining']], 'Empty and zero-price carts get teaser progress without rewards');
$empty = $evaluate(['min_amount' => 20], $context([]))[0];
checkEngineResult([false, 'amount', 0.0, 20.0], [$empty['eligible'], $empty['metric'], $empty['progress'], $empty['remaining']], 'An empty cart can see a public amount teaser');

$cart = $context([
    $line('茶', 1, 12, [22]), $line('茶', 2, 11, [22]), $line('coffee', 2, 25, [22]),
    $line('unlisted', 10, 500, [22]), $line('pouch', 10, 500, [22]),
    $line('茶', 10, 500, [24]), $line('茶', 10, 500, [22, 23]),
]);
$filters = [
    'include_skus' => ['茶', 'coffee', 'pouch'], 'exclude_skus' => ['pouch'],
    'category_ids' => [22], 'exclude_category_ids' => [23],
];
foreach ([
    'spend' => [42, 2],
    'cart' => [1, 1],
    'quantity' => [2, 2],
    'per_sku' => [3, 1],
    'distinct' => [1, 2],
] as $trigger => [$threshold, $expectedLimit]) {
    $offer = $evaluate($filters + ['trigger' => $trigger, 'threshold' => $threshold, 'min_amount' => 84, 'max_amount' => 84, 'min_qty' => 5], $cart)[0];
    checkEngineResult($expectedLimit, $offer['limit'], $trigger . ' counts only qualifying paid lines');
}
checkEngineResult([], $evaluate($filters + ['max_amount' => 83.99], $cart), 'A cart over the maximum amount hides the campaign');
checkEngineResult(false, $evaluate($filters + ['min_qty' => 5.01], $cart)[0]['eligible'], 'Quantity minimum uses a fractional boundary');
checkEngineResult(3, $evaluate(['trigger' => 'spend', 'threshold' => 0.1], $context([$line('decimal', 1, 0.3)]))[0]['limit'], 'Decimal arithmetic preserves exact award boundaries');
checkEngineResult(2, $evaluate(['trigger' => 'spend', 'threshold' => 0.1], $context([$line('decimal', 1, 0.29999)]))[0]['limit'], 'A real subtotal shortfall stays below the milestone');
checkEngineResult(0, $evaluate(['trigger' => 'spend', 'threshold' => 999999999], $context([$line('large', 1, 999999998.99)]))[0]['limit'], 'A cent of shortfall stays below a large threshold');
$finalAward = $evaluate(['trigger' => 'spend', 'threshold' => 10, 'max_amount' => 19])[0];
checkEngineResult([1.0, 0.0], [$finalAward['progress'], $finalAward['remaining']], 'Spend progress stops when the maximum amount prevents another award');
$next = $evaluate(['trigger' => 'per_sku', 'threshold' => 2], $context([$line('茶', 2.5, 5), $line('coffee', 1.5, 5)]))[0];
checkEngineResult([true, 0.75, 0.5], [$next['eligible'], $next['progress'], $next['remaining']], 'A repeat-by-SKU offer shows the nearest next milestone');

$dynamic = $filters + ['threshold' => 2, 'units' => 2, 'cap' => 3];
checkEngineResult(['coffee' => 2, '茶' => 1], $evaluate($dynamic + ['trigger' => 'same'], $cart)[0]['selected'], 'Same SKU rewards preserve independent SKU budgets under the campaign cap');
checkEngineResult(['茶' => 2], $evaluate($dynamic + ['trigger' => 'same'], $cart, [1 => ['items' => ['茶' => 3]]])[0]['selected'], 'Unused same SKU budget cannot lift another SKU limit');
checkEngineResult(['茶' => 3], $evaluate($dynamic + ['trigger' => 'cheapest'], $cart)[0]['selected'], 'Cheapest picks the lowest qualifying paid price');
checkEngineResult(['coffee' => 3], $evaluate($dynamic + ['trigger' => 'most_expensive'], $cart)[0]['selected'], 'Most expensive picks the highest qualifying paid price');
$tieCart = $context([$line('茶', 1, 10), $line('123', 1, 10)]);
checkEngineResult([123 => 1], $evaluate(['trigger' => 'cheapest', 'threshold' => 2], $tieCart)[0]['selected'], 'Ties use stable SKU order and preserve numeric SKUs');
checkEngineResult([], $evaluate(['trigger' => 'cheapest', 'threshold' => 2], $tieCart, [], ['茶' => $inventory['茶']]), 'Cheapest requires sufficient stock of the matching SKU');

$repeat = ['trigger' => 'quantity', 'threshold' => 1, 'units' => 2, 'cap' => 5, 'per_sku_cap' => 3];
$three = $context([$line('paid', 3, 10)]);
checkEngineResult(['sample' => 3, 'pouch' => 2], $evaluate($repeat, $three)[0]['selected'], 'Auto fills SKUs in order across both campaign and SKU caps');
checkEngineResult(['sample' => 1, 'pouch' => 2], $evaluate($repeat, $three, [1 => ['items' => ['sample' => 1, 'pouch' => 2, 'unknown' => 99]]])[0]['selected'], 'Explicit auto quantities constrain selection');
checkEngineResult([], $evaluate($repeat, $three, [1 => ['items' => []]])[0]['selected'], 'An explicit empty choice suppresses automatic allocation');
checkEngineResult([], $evaluate($repeat + ['mode' => 'choose'], $three)[0]['selected'], 'Choose waits for a selection');
checkEngineResult(['sample' => 3, 'pouch' => 2], $evaluate($repeat + ['mode' => 'choose'], $three, [1 => ['items' => ['sample' => 99, 'pouch' => 99]]])[0]['selected'], 'Choose validates both caps when requested quantities exceed the entitlement');
checkEngineResult(['sample' => 2, 'pouch' => 2], $evaluate($repeat + ['mode' => 'all'])[0]['selected'], 'All awards the configured units of each available gift');
checkEngineResult(['pouch' => 1], $evaluate($repeat + ['mode' => 'all'], $paid, [1 => ['items' => ['pouch' => 1]]])[0]['selected'], 'Explicit quantities constrain an all campaign');
$declined = $evaluate($repeat, $three, [1 => ['declined' => true, 'items' => ['sample' => 1]]])[0];
checkEngineResult([true, []], [$declined['declined'], $declined['selected']], 'Decline takes precedence over explicit choices');

foreach ([
    ['fixed', 2, 0, 2.0, 2.0], ['fixed', 13, 14, 10.0, 4.0],
    ['percent', 25, 0, 7.5, 3.0], ['percent', 100, 0, 0.0, 0.0],
    ['amount', 6, 3, 4.0, 3.0],
] as [$type, $value, $floor, $first, $second]) {
    $fields = ['price_type' => $type, 'value' => $value, 'floor' => $floor];
    checkEngineResult([$first, $second], array_column($evaluate($fields)[0]['options'], 'price'), $type . ' pricing observes floor and retail price');
    checkEngineResult([], $evaluate($fields)[0]['selected'], $type . ' offers require an explicit choice');
    checkEngineResult(['sample' => 1], $evaluate($fields, $paid, [1 => ['items' => ['sample' => 1]]])[0]['selected'], $type . ' offers accept explicit choices');
}
checkEngineResult([0.0, 0.0], array_column($evaluate(['price_type' => 'free', 'floor' => 5])[0]['options'], 'price'), 'Free campaigns always price gifts at zero');

$limitedStock = ['sample' => ['qty' => 2, 'price' => 10.0]];
$checkBundleStock = [
    'bundle' => [
        'qty' => 2, 'price' => 22.0, 'bundle' => ['dynamic' => true],
        'stock' => ['sample' => 2, 'pouch' => 1], 'stock_qty' => ['sample' => 4, 'pouch' => 4],
    ],
    'sample' => ['qty' => 4, 'price' => 10.0, 'stock' => ['sample' => 1], 'stock_qty' => ['sample' => 4]],
];
$bundleCampaign = ['gift_skus' => ['bundle', 'sample'], 'units' => 3, 'cap' => 3];
checkEngineResult(
    ['bundle' => 2],
    $evaluate($bundleCampaign, $paid, [], $checkBundleStock)[0]['selected'],
    'Automatic allocation spends bundle component stock before a standalone reward',
);
checkEngineResult(
    ['sample' => 3],
    $evaluate(['price_type' => 'percent', 'value' => 50] + $bundleCampaign, $paid,
        [1 => ['items' => ['bundle' => 2, 'sample' => 3]]], $checkBundleStock)[0]['selected'],
    'Dynamic bundles are excluded from promotional-price offers',
);
$bundlesThenComponents = [
    $campaign(['gift_skus' => ['bundle']]),
    $campaign(['id' => 2, 'gift_skus' => ['sample'], 'units' => 4]),
];
checkEngineResult(
    [['bundle' => 1], ['sample' => 2]],
    array_column($engine->evaluate($bundlesThenComponents, $paid, $checkBundleStock), 'selected'),
    'A bundle consumes its component allocation across later campaigns',
);
checkEngineResult(
    ['bundle' => 1, 'sample' => 1],
    $evaluate(['sku_limits' => ['bundle' => 1, 'sample' => 1]] + $bundleCampaign, $paid, [], $checkBundleStock)[0]['selected'],
    'Hard SKU limits apply alongside campaign and component limits',
);
checkEngineResult(
    ['sample' => 3],
    $evaluate(['sku_limits' => ['bundle' => 0]] + $bundleCampaign, $paid, [], $checkBundleStock)[0]['selected'],
    'A hard zero limit removes the reward SKU from the offer',
);

$ordered = [
    $campaign(['id' => 3, 'priority' => 9]),
    $campaign(['id' => 2, 'priority' => 8]),
    $campaign(['id' => 5, 'priority' => 8]),
    $campaign(['id' => 7, 'priority' => 7]),
];
$offers = $engine->evaluate($ordered, $paid, $limitedStock, [7 => ['declined' => true]]);
checkEngineResult([7, 2, 5], array_column($offers, 'id'), 'Priority and ID order determine the allocations of shared stock');
checkEngineResult([[], ['sample' => 1], ['sample' => 1]], array_column($offers, 'selected'), 'Declined offers leave stock for later campaigns');
checkEngineResult([7, 2, 5], array_column($engine->evaluate($ordered, $paid, $limitedStock, [7 => ['items' => []]]), 'id'), 'Reevaluation uses stock consistently across explicit choices');

$exclusive = [
    $campaign(['id' => 4, 'priority' => 4]),
    $campaign(['id' => 3, 'priority' => 3, 'stop' => 1]),
    $campaign(['id' => 2, 'priority' => 2, 'pool' => 'seasonal']),
    $campaign(['id' => 1, 'priority' => 1, 'pool' => 'seasonal', 'min_amount' => 20, 'stop' => 1]),
];
checkEngineResult([1, 2, 3], array_column($engine->evaluate($exclusive, $paid, $inventory), 'id'), 'A teaser does not claim the pool or activate stop');
checkEngineResult([1], array_column($engine->evaluate($exclusive, $three, $inventory), 'id'), 'An eligible stop prevents later campaigns');
unset($exclusive[3]['stop']);
checkEngineResult([1, 3], array_column($engine->evaluate($exclusive, $three, $inventory, [1 => ['declined' => true]]), 'id'), 'The first eligible offer claims its pool when declined');

$variant = ['lines' => [['sku' => 'small', 'parent_sku' => 'shirt', 'qty' => 1, 'price' => 18]]];
checkEngineResult(true, $engine->evaluate([$campaign(['include_skus' => ['shirt']])], $variant, $inventory)[0]['eligible'], 'A parent SKU includes selected variants');
checkEngineResult(false, $engine->evaluate([$campaign(['exclude_skus' => ['shirt']])], $variant, $inventory)[0]['eligible'], 'A parent exclusion covers selected variants');

checkEngineResult(['sample' => 1], $evaluate(['mode' => 'all', 'remaining_budget' => 13.99])[0]['selected'],
    'An automatic campaign cannot overspend across two individually affordable options');
checkEngineResult(['sample' => 1, 'pouch' => 1], $evaluate(['mode' => 'all', 'remaining_budget' => 14])[0]['selected'],
    'Allow the exact combined savings budget');

echo "Engine checks passed: {$checks}\n";
