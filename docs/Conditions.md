# Condition groups

Conditions are optional. An empty array, empty string, null, or a root containing only a valid `match` normalizes to an unrestricted condition. Otherwise supply an array with `match` (`all` or `any`) and a nonempty `groups` list. Each group has its own `match` and a nonempty `rules` list. At most eight groups and twelve rules per group are accepted.

Each rule has a `field`, `operator`, and `value`. String and numeric scalar values normalize to strings. Numeric fields are `subtotal`, `quantity`, `distinct`, `orders`, `spend`, `days_since_order`, `account_days`, and `group_id`. Their operators are `eq`, `neq`, `gt`, `gte`, `lt`, and `lte`. Values are ordinary decimal strings, including zero and negative values. Numeric comparisons use decimal string arithmetic to avoid floating-point rounding in the evaluator. Callers should supply precise decimal strings for monetary context values. `orders` counts prior noncanceled orders and `spend` is prior base-currency spending.

Set fields are `skus`, `categories`, `countries`, `purchased_skus`, `purchased_categories`, and `attribute`. Operators are `in` (any overlap) and `not_in` (no overlap). A value contains up to 100 comma- or newline-separated tokens and at most 2,000 bytes. An `attribute` rule also specifies an `attribute` catalog attribute code. Its context is `attributes[code]`. Set context values are arrays of strings or integers and are compared as exact, case-sensitive strings. An available empty set is distinct from missing context. Missing or null fields never match, including negative operators, so callers must omit history fields when history is unavailable.

```php
$conditions = [
    'match' => 'all',
    'groups' => [[
        'match' => 'any',
        'rules' => [
            ['field' => 'subtotal', 'operator' => 'gte', 'value' => '50.00'],
            ['field' => 'attribute', 'attribute' => 'color', 'operator' => 'in', 'value' => 'blue,17'],
        ],
    ]],
];
```

Malformed input raises a localized exception and is never silently discarded. Run `php Test/Conditions.php` from the module directory to exercise the standalone evaluator.
