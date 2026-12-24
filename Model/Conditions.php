<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\Exception\LocalizedException;

/** Validates and evaluates merchant-defined condition groups against a prepared context. */
class Conditions
{
    private const NUMERIC = ['subtotal', 'quantity', 'distinct', 'orders', 'spend', 'days_since_order', 'account_days', 'group_id'];
    private const SETS = ['skus', 'categories', 'countries', 'purchased_skus', 'purchased_categories', 'attribute'];
    private const COMPARISONS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'];

    public function normalize(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (is_array($raw) && count($raw) === 1 && $this->isMatch($raw['match'] ?? null)) {
            return [];
        }
        if (!is_array($raw) || !$this->hasOnlyKeys($raw, ['match', 'groups']) || !$this->isMatch($raw['match'] ?? null)
            || !isset($raw['groups']) || !is_array($raw['groups']) || !array_is_list($raw['groups'])
            || count($raw['groups']) < 1 || count($raw['groups']) > 8) {
            $this->invalid();
        }
        $groups = [];
        foreach ($raw['groups'] as $group) {
            if (!is_array($group) || !$this->hasOnlyKeys($group, ['match', 'rules']) || !$this->isMatch($group['match'] ?? null)
                || !isset($group['rules']) || !is_array($group['rules']) || !array_is_list($group['rules'])
                || count($group['rules']) < 1 || count($group['rules']) > 12) {
                $this->invalid();
            }
            $rules = [];
            foreach ($group['rules'] as $rule) {
                if (!is_array($rule) || !$this->hasOnlyKeys($rule, ['field', 'operator', 'value', 'attribute'])
                    || !isset($rule['field'], $rule['operator'], $rule['value'])
                    || !is_string($rule['field']) || !is_string($rule['operator'])
                    || (!is_string($rule['value']) && !is_int($rule['value']) && !is_float($rule['value']))
                    || strlen((string) $rule['value']) > 2000) {
                    $this->invalid();
                }
                $field = $rule['field'];
                $value = trim((string) $rule['value']);
                if (in_array($field, self::NUMERIC, true)) {
                    if (!in_array($rule['operator'], self::COMPARISONS, true) || !$this->number($value)
                        || array_key_exists('attribute', $rule)) {
                        $this->invalid();
                    }
                } elseif (in_array($field, self::SETS, true)) {
                    if (!in_array($rule['operator'], ['in', 'not_in'], true) || !$this->tokens($value)) {
                        $this->invalid();
                    }
                    if ($field === 'attribute') {
                        if (!isset($rule['attribute']) || !is_string($rule['attribute'])
                            || !preg_match('/\A[a-z][a-z0-9_]{0,254}\z/D', $rule['attribute'])) {
                            $this->invalid();
                        }
                    } elseif (array_key_exists('attribute', $rule)) {
                        $this->invalid();
                    }
                } else {
                    $this->invalid();
                }
                $normalized = ['field' => $field, 'operator' => $rule['operator'], 'value' => $value];
                if ($field === 'attribute') {
                    $normalized['attribute'] = $rule['attribute'];
                }
                $rules[] = $normalized;
            }
            $groups[] = ['match' => $group['match'], 'rules' => $rules];
        }
        return ['match' => $raw['match'], 'groups' => $groups];
    }

    public function matches(array $conditions, array $context): bool
    {
        $conditions = $this->normalize($conditions);
        if ($conditions === []) {
            return true;
        }
        $results = [];
        foreach ($conditions['groups'] as $group) {
            $rules = [];
            foreach ($group['rules'] as $rule) {
                $rules[] = $this->matchesRule($rule, $context);
            }
            $results[] = $this->combine($group['match'], $rules);
        }
        return $this->combine($conditions['match'], $results);
    }

    private function matchesRule(array $rule, array $context): bool
    {
        $field = $rule['field'];
        if ($field === 'attribute') {
            $value = $context['attributes'][$rule['attribute']] ?? null;
        } else {
            $value = $context[$field] ?? null;
        }
        if ($value === null) {
            return false;
        }
        if (in_array($field, self::NUMERIC, true)) {
            if ((!is_string($value) && !is_int($value) && !is_float($value)) || !$this->number((string) $value)) {
                return false;
            }
            $cmp = $this->compare((string) $value, $rule['value']);
            return match ($rule['operator']) {
                'eq' => $cmp === 0, 'neq' => $cmp !== 0, 'gt' => $cmp > 0,
                'gte' => $cmp >= 0, 'lt' => $cmp < 0, 'lte' => $cmp <= 0,
            };
        }
        if (!is_array($value)) {
            return false;
        }
        $actual = [];
        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item)) {
                return false;
            }
            $actual[] = (string) $item;
        }
        $intersects = count(array_intersect($this->tokens($rule['value']), $actual)) > 0;
        return $rule['operator'] === 'in' ? $intersects : !$intersects;
    }

    private function tokens(string $value): array
    {
        $tokens = array_map('trim', preg_split('/[,\r\n]+/', $value));
        if (count($tokens) > 100 || in_array('', $tokens, true)) {
            return [];
        }
        return $tokens;
    }

    private function number(string $value): bool
    {
        return (bool) preg_match('/\A-?(?:0|[0-9]+)(?:\.[0-9]+)?\z/D', $value);
    }

    /** Compare decimal strings without float rounding or integer overflow. */
    private function compare(string $left, string $right): int
    {
        $parts = static function (string $number): array {
            $negative = str_starts_with($number, '-');
            $number = ltrim($number, '-');
            [$whole, $fraction] = array_pad(explode('.', $number, 2), 2, '');
            $whole = ltrim($whole, '0') ?: '0';
            $fraction = rtrim($fraction, '0');
            return [$negative && ($whole !== '0' || $fraction !== ''), $whole, $fraction];
        };
        [$ln, $lw, $lf] = $parts($left);
        [$rn, $rw, $rf] = $parts($right);
        if ($ln !== $rn) {
            return $ln ? -1 : 1;
        }
        $cmp = strlen($lw) <=> strlen($rw);
        if ($cmp === 0) {
            $cmp = strcmp($lw, $rw) <=> 0;
        }
        if ($cmp === 0) {
            $length = max(strlen($lf), strlen($rf));
            $cmp = strcmp(str_pad($lf, $length, '0'), str_pad($rf, $length, '0')) <=> 0;
        }
        return $ln ? -$cmp : $cmp;
    }

    private function combine(string $match, array $results): bool
    {
        return $match === 'all' ? !in_array(false, $results, true) : in_array(true, $results, true);
    }

    private function isMatch(mixed $match): bool
    {
        return in_array($match, ['all', 'any'], true);
    }

    private function hasOnlyKeys(array $value, array $keys): bool
    {
        return count(array_diff(array_keys($value), $keys)) === 0;
    }

    private function invalid(): never
    {
        throw new LocalizedException(__('Invalid conditions. Check the groups, fields, operators and values.'));
    }
}
