<?php

namespace App\Sync\Filtering;

use App\Sync\Decisions\ProductSyncDecision;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Support\DecimalNumber;
use App\Sync\Support\FieldPath;
use BackedEnum;
use InvalidArgumentException;

/**
 * Decides what to do with one source product.
 *
 * Decision order:
 *  1. synced_hash is null (never pushed successfully) → create_policy decides:
 *     Create, or SkipCreate. update_filter and bypass_filter do not apply.
 *  2. source_hash === synced_hash → SkipUnchanged (filters are not evaluated).
 *  3. bypass_filter matches → Update (bypassed = true), whatever update_filter says.
 *  4. update_filter passes → Update; otherwise DeferUpdate.
 *
 * Change detection compares the current source hash with the hash that was
 * last pushed successfully, not with the previously seen source hash. A
 * deferred, skipped or failed change therefore stays pending and is
 * considered again on every later run until it is pushed.
 *
 * Condition semantics (all deterministic, no type juggling):
 *  - A missing field fails every operator (reason missing_field), including
 *    not_equals and not_in.
 *  - A field that exists with null: equals null passes; not_equals "x" passes;
 *    in/not_in check for null in the list; ordering operators fail (type_mismatch).
 *  - equals/in: if either side is an int or float, both sides are compared as
 *    exact decimals ("129.90" equals 129.9; "abc" never equals 5). Otherwise
 *    the values must have the same type and be identical: strings are
 *    case-sensitive and untrimmed, and true never equals 1 or "1".
 *  - >, >=, <, <=: the product value must be an int, a finite float or a plain
 *    decimal string ("12.50"); anything else, including bools and null, fails
 *    with type_mismatch. Comparison is exact (no float rounding).
 *  - A product value that is an array or object fails every operator (type_mismatch).
 */
final class ProductFilterService
{
    public function decide(array $product, string $sourceHash, ?string $syncedHash, FilterConfig $config): ProductSyncDecision
    {
        self::assertHash($sourceHash, 'sourceHash');
        if ($syncedHash !== null) {
            self::assertHash($syncedHash, 'syncedHash');
        }

        if ($syncedHash === null) {
            if ($config->createPolicy === null || $config->createPolicy->isEmpty()) {
                return new ProductSyncDecision(SyncDecision::Create, 'no_create_policy', $sourceHash, null);
            }

            $result = $this->evaluate($config->createPolicy, $product);

            return $result->passed
                ? new ProductSyncDecision(SyncDecision::Create, 'create_policy_passed', $sourceHash, null, evaluation: $result)
                : new ProductSyncDecision(SyncDecision::SkipCreate, 'create_policy_rejected', $sourceHash, null, evaluation: $result);
        }

        if (hash_equals($syncedHash, $sourceHash)) {
            return new ProductSyncDecision(SyncDecision::SkipUnchanged, 'unchanged', $sourceHash, $syncedHash);
        }

        if ($config->bypassFilter !== null && ! $config->bypassFilter->isEmpty()) {
            $bypass = $this->evaluate($config->bypassFilter, $product);
            if ($bypass->passed) {
                return new ProductSyncDecision(SyncDecision::Update, 'bypass_filter_matched', $sourceHash, $syncedHash, bypassed: true, evaluation: $bypass);
            }
        }

        if ($config->updateFilter === null || $config->updateFilter->isEmpty()) {
            return new ProductSyncDecision(SyncDecision::Update, 'no_update_filter', $sourceHash, $syncedHash);
        }

        $result = $this->evaluate($config->updateFilter, $product);

        return $result->passed
            ? new ProductSyncDecision(SyncDecision::Update, 'update_filter_passed', $sourceHash, $syncedHash, evaluation: $result)
            : new ProductSyncDecision(SyncDecision::DeferUpdate, 'update_filter_rejected', $sourceHash, $syncedHash, evaluation: $result);
    }

    /**
     * Evaluate every rule (no short-circuit, so results list every failure).
     * With no rules, "all" passes and "any" fails.
     */
    public function evaluate(RuleGroup $group, array $product): RuleGroupResult
    {
        $outcomes = array_map(fn (Condition $c) => $this->evaluateCondition($c, $product), $group->rules);
        $passed = array_map(fn (ConditionOutcome $o) => $o->passed, $outcomes);

        return new RuleGroupResult(
            $group->match === MatchMode::All ? ! in_array(false, $passed, true) : in_array(true, $passed, true),
            $group->match,
            $outcomes,
        );
    }

    public function evaluateCondition(Condition $condition, array $product): ConditionOutcome
    {
        [$found, $actual] = FieldPath::get($product, $condition->field);

        if (! $found) {
            return new ConditionOutcome($condition, false, ConditionReason::MissingField);
        }

        if ($actual instanceof BackedEnum) {
            $actual = $actual->value;
        }

        if (is_array($actual) || is_object($actual) || (is_float($actual) && ! is_finite($actual))) {
            return new ConditionOutcome($condition, false, ConditionReason::TypeMismatch);
        }

        $expected = $condition->value;

        $passed = match ($condition->operator) {
            Operator::Equals => self::equals($actual, $expected),
            Operator::NotEquals => ! self::equals($actual, $expected),
            Operator::In => self::inList($actual, $expected),
            Operator::NotIn => ! self::inList($actual, $expected),
            default => self::order($actual, $expected, $condition->operator),
        };

        if ($passed === null) {
            return new ConditionOutcome($condition, false, ConditionReason::TypeMismatch);
        }

        return new ConditionOutcome($condition, $passed, $passed ? ConditionReason::Matched : ConditionReason::NotMatched);
    }

    private static function equals(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }

        if (is_bool($actual) || is_bool($expected)) {
            return $actual === $expected;
        }

        if (is_int($actual) || is_float($actual) || is_int($expected) || is_float($expected)) {
            $a = DecimalNumber::canonical($actual);
            $e = DecimalNumber::canonical($expected);

            return $a !== null && $a === $e;
        }

        return $actual === $expected;
    }

    private static function inList(mixed $actual, array $list): bool
    {
        foreach ($list as $item) {
            if (self::equals($actual, $item)) {
                return true;
            }
        }

        return false;
    }

    /** null = not comparable */
    private static function order(mixed $actual, mixed $expected, Operator $operator): ?bool
    {
        $a = DecimalNumber::canonical($actual);
        $e = DecimalNumber::canonical($expected);

        if ($a === null || $e === null) {
            return null;
        }

        $cmp = DecimalNumber::compare($a, $e);

        return match ($operator) {
            Operator::GreaterThan => $cmp > 0,
            Operator::GreaterThanOrEqual => $cmp >= 0,
            Operator::LessThan => $cmp < 0,
            Operator::LessThanOrEqual => $cmp <= 0,
        };
    }

    private static function assertHash(string $hash, string $name): void
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new InvalidArgumentException("{$name} must be a lowercase hex SHA-256 hash");
        }
    }
}
