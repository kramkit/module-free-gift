<?php
declare(strict_types=1);

namespace Magento\Framework\Exception {
    class LocalizedException extends \Exception {}
}
namespace {
    function __(string $message): string { return $message; }
    require __DIR__ . '/../Model/Conditions.php';

    $conditions = new \KramKit\FreeGift\Model\Conditions();
    $rule = static fn (string $field, string $operator, string $value): array => compact('field', 'operator', 'value');
    $wrap = static fn (array $rules): array => ['match' => 'all', 'groups' => [['match' => 'all', 'rules' => $rules]]];
    $check = static function (bool $result, string $message): void {
        if (!$result) { throw new \RuntimeException($message); }
    };
    $invalid = static function (mixed $input) use ($conditions, $check): void {
        try { $conditions->normalize($input); } catch (\Magento\Framework\Exception\LocalizedException $e) { return; }
        $check(false, 'Expected invalid input to throw');
    };

    $check($conditions->normalize(null) === [], 'null is unrestricted');
    $check($conditions->matches([], []), 'empty conditions match');
    $check($conditions->normalize(['match' => 'all']) === [], 'match-only root is unrestricted');
    $integer = ['field' => 'orders', 'operator' => 'eq', 'value' => 0];
    $check($conditions->normalize($wrap([$integer]))['groups'][0]['rules'][0]['value'] === '0', 'scalar values normalize to strings');
    $data = ['match' => 'any', 'groups' => [
        ['match' => 'all', 'rules' => [$rule('subtotal', 'gte', '15.00'), $rule('skus', 'in', "A,B\nC")]],
        ['match' => 'any', 'rules' => [$rule('orders', 'gt', '0'), $rule('group_id', 'eq', '3')]],
    ]];
    $check($conditions->matches($data, ['subtotal' => '15', 'skus' => ['C']]), 'all group matches');
    $check($conditions->matches($data, ['group_id' => 3]), 'any group matches');
    $check(!$conditions->matches($data, []), 'missing context does not match');
    foreach (['neq', 'lt', 'lte', 'gt', 'gte'] as $operator) {
        $check(!$conditions->matches($wrap([$rule('orders', $operator, '0')]), []), 'missing numeric must not match ' . $operator);
    }
    $check(!$conditions->matches($wrap([$rule('purchased_skus', 'not_in', 'A')]), []), 'missing history does not match negative');
    $check($conditions->matches($wrap([$rule('purchased_skus', 'not_in', 'A')]), ['purchased_skus' => []]), 'known empty set matches negative');
    $check(!$conditions->matches($wrap([$rule('purchased_skus', 'not_in', 'A')]), ['purchased_skus' => ['A']]), 'overlap fails negative');
    $check($conditions->matches($wrap([$rule('subtotal', 'gt', '999999999999999999.000000000000000001')]), ['subtotal' => '999999999999999999.000000000000000002']), 'exact large decimal comparison');
    $check($conditions->matches($wrap([$rule('subtotal', 'eq', '-0.00')]), ['subtotal' => '0']), 'negative zero equality');
    $check($conditions->matches($wrap([$rule('subtotal', 'lt', '-1.1')]), ['subtotal' => '-1.11']), 'negative decimal order');
    $attribute = $rule('attribute', 'in', '17,blue') + ['attribute' => 'color'];
    $check($conditions->matches($wrap([$attribute]), ['attributes' => ['color' => [17]]]), 'attribute option ID');
    $check(!$conditions->matches($wrap([$attribute]), ['attributes' => []]), 'missing attribute');
    $invalid('json');
    $invalid(['match' => 'all', 'groups' => []]);
    $invalid($wrap([]));
    $invalid($wrap([$rule('subtotal', 'eq', '1e3')]));
    $invalid($wrap([$rule('subtotal', 'eq', '')]));
    $invalid($wrap([$rule('skus', 'in', implode(',', array_fill(0, 101, 'A')))]));
    $invalid($wrap([$rule('skus', 'in', str_repeat('A', 2001))]));
    $invalid($wrap([$rule('attribute', 'in', 'red') + ['attribute' => '../bad']]));
    $invalid(['match' => 'all', 'groups' => array_fill(0, 9, ['match' => 'all', 'rules' => [$rule('orders', 'eq', '0')]])]);
    $invalid($wrap(array_fill(0, 13, $rule('orders', 'eq', '0'))));
    echo "Conditions tests passed\n";
}
