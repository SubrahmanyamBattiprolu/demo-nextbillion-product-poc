<?php

namespace Tests\Unit\Sync;

use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Filtering\FilterConfig;
use App\Sync\Filtering\MatchMode;
use App\Sync\Filtering\Operator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FilterConfigTest extends TestCase
{
    private static function group(array $rule, string $match = 'all'): array
    {
        return ['update_filter' => ['match' => $match, 'rules' => [$rule]]];
    }

    public function test_absent_config_has_no_groups(): void
    {
        foreach ([null, []] as $input) {
            $config = FilterConfig::fromArray($input);
            $this->assertNull($config->createPolicy);
            $this->assertNull($config->updateFilter);
            $this->assertNull($config->bypassFilter);
        }
    }

    public function test_null_group_is_the_same_as_absent(): void
    {
        $this->assertNull(FilterConfig::fromArray(['bypass_filter' => null])->bypassFilter);
    }

    public function test_valid_config_is_parsed(): void
    {
        $config = FilterConfig::fromArray([
            'create_policy' => ['rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'active']]],
            'update_filter' => ['match' => 'any', 'rules' => [
                ['field' => 'price', 'operator' => '>=', 'value' => 1],
                ['field' => 'source_payload.tier', 'operator' => 'not_in', 'value' => ['b2b', null]],
            ]],
            'bypass_filter' => ['match' => 'any', 'rules' => []],
        ]);

        $this->assertSame(MatchMode::All, $config->createPolicy->match, 'match defaults to all');
        $this->assertSame(MatchMode::Any, $config->updateFilter->match);
        $this->assertSame(Operator::GreaterThanOrEqual, $config->updateFilter->rules[0]->operator);
        $this->assertSame('source_payload.tier', $config->updateFilter->rules[1]->field);
        $this->assertTrue($config->bypassFilter->isEmpty());
    }

    public static function validRules(): array
    {
        return [
            'equals string' => [['field' => 'a', 'operator' => 'equals', 'value' => 'x']],
            'equals int' => [['field' => 'a', 'operator' => 'equals', 'value' => 1]],
            'equals float' => [['field' => 'a', 'operator' => 'equals', 'value' => 1.5]],
            'equals bool' => [['field' => 'a', 'operator' => 'equals', 'value' => false]],
            'equals null' => [['field' => 'a', 'operator' => 'equals', 'value' => null]],
            'not_equals' => [['field' => 'a', 'operator' => 'not_equals', 'value' => 'x']],
            '>' => [['field' => 'a', 'operator' => '>', 'value' => 0]],
            '>=' => [['field' => 'a', 'operator' => '>=', 'value' => -1.25]],
            '<' => [['field' => 'a', 'operator' => '<', 'value' => 100]],
            '<=' => [['field' => 'a', 'operator' => '<=', 'value' => 99.99]],
            'in' => [['field' => 'a', 'operator' => 'in', 'value' => ['x', 1, 2.5, true, null]]],
            'not_in' => [['field' => 'a', 'operator' => 'not_in', 'value' => ['x']]],
        ];
    }

    #[DataProvider('validRules')]
    public function test_every_operator_accepts_its_value_type(array $rule): void
    {
        $this->assertCount(1, FilterConfig::fromArray(self::group($rule))->updateFilter->rules);
    }

    public static function invalidConfigs(): array
    {
        $rule = fn (mixed $op, mixed $value, string $field = 'price') => self::group(['field' => $field, 'operator' => $op, 'value' => $value]);

        return [
            // structure
            'not an object' => ['filters', 'filters: must be an object'],
            'list' => [[['field' => 'a']], 'filters: must be an object'],
            'unknown top-level key' => [['delete_policy' => []], 'filters.delete_policy: unknown key'],
            'group not object' => [['update_filter' => 'status = active'], 'filters.update_filter: must be an object'],
            'group unknown key' => [['update_filter' => ['rules' => [], 'when' => 'x']], 'filters.update_filter.when: unknown key'],
            'rules missing' => [['update_filter' => ['match' => 'all']], 'filters.update_filter.rules: is required'],
            'rules not list' => [['update_filter' => ['rules' => ['a' => []]]], 'filters.update_filter.rules: must be a list'],
            'bad match' => [['update_filter' => ['match' => 'some', 'rules' => []]], 'filters.update_filter.match: must be "all" or "any"'],
            'too many rules' => [['update_filter' => ['rules' => array_fill(0, 51, ['field' => 'a', 'operator' => 'equals', 'value' => 1])]], 'at most 50 rules'],
            'rule not object' => [['update_filter' => ['rules' => ['price > 5']]], 'filters.update_filter.rules.0: must be an object'],
            'rule unknown key' => [self::group(['field' => 'a', 'operator' => 'equals', 'value' => 1, 'callback' => 'strtolower']), 'rules.0.callback: unknown key'],
            'value key missing' => [self::group(['field' => 'a', 'operator' => 'equals']), 'rules.0.value: is required'],
            'field missing' => [self::group(['operator' => 'equals', 'value' => 1]), 'rules.0.field: is required'],
            // fields
            'field with code' => [$rule('equals', 1, "price; system('id')"), 'is not a valid field path'],
            'field wildcard' => [$rule('equals', 1, 'variants.*.price'), 'is not a valid field path'],
            'field arrow' => [$rule('equals', 1, 'source_payload->x'), 'is not a valid field path'],
            // operators
            'operator alias gt' => [$rule('gt', 1), 'unsupported operator "gt"; allowed: equals, not_equals, >, >=, <, <=, in, not_in'],
            'operator ==' => [$rule('==', 1), 'unsupported operator "=="'],
            'operator case' => [$rule('EQUALS', 1), 'unsupported operator "EQUALS"'],
            'operator like' => [$rule('like', 'a%'), 'unsupported operator "like"'],
            'operator function name' => [$rule('in_array', ['x']), 'unsupported operator "in_array"'],
            'operator not a string' => [$rule(null, 1), 'unsupported operator null'],
            // value types
            '> with numeric string' => [$rule('>', '10'), 'operator ">" needs a number, got "10"'],
            '>= with bool' => [$rule('>=', true), 'operator ">=" needs a number, got bool'],
            '< with null' => [$rule('<', null), 'operator "<" needs a number, got null'],
            '<= with list' => [$rule('<=', [1]), 'operator "<=" needs a number, got array'],
            '> with NAN' => [$rule('>', NAN), 'needs a number, got float'],
            'in with scalar' => [$rule('in', 'active'), 'operator "in" needs a non-empty list, got "active"'],
            'in empty' => [$rule('in', []), 'operator "in" needs a non-empty list'],
            'in with map' => [$rule('in', ['a' => 'x']), 'operator "in" needs a non-empty list'],
            'not_in nested list' => [$rule('not_in', ['x', ['y']]), 'item 1 must be a string, number, boolean or null, got array'],
            'in too long' => [$rule('in', range(1, 1001)), 'at most 1000 list items'],
            'equals with list' => [$rule('equals', ['x']), 'operator "equals" needs a string, number, boolean or null, got array'],
            'not_equals with object' => [$rule('not_equals', ['k' => 'v']), 'operator "not_equals" needs a string, number, boolean or null'],
        ];
    }

    #[DataProvider('invalidConfigs')]
    public function test_invalid_config_is_rejected(mixed $config, string $expectedError): void
    {
        try {
            FilterConfig::fromArray($config);
            $this->fail('Expected InvalidSyncConfiguration');
        } catch (InvalidSyncConfiguration $e) {
            $this->assertStringContainsString($expectedError, implode("\n", $e->errors));
        }
    }

    public function test_errors_from_every_group_are_reported_with_paths(): void
    {
        try {
            FilterConfig::fromArray([
                'create_policy' => ['rules' => [['field' => 'a', 'operator' => 'gt', 'value' => 1]]],
                'update_filter' => ['rules' => [
                    ['field' => 'a', 'operator' => 'equals', 'value' => 1],
                    ['field' => 'b', 'operator' => '>', 'value' => 'x'],
                ]],
                'bypass_filter' => ['match' => 'every', 'rules' => []],
            ]);
            $this->fail('Expected InvalidSyncConfiguration');
        } catch (InvalidSyncConfiguration $e) {
            $this->assertCount(3, $e->errors);
            $this->assertStringStartsWith('filters.create_policy.rules.0.operator:', $e->errors[0]);
            $this->assertStringStartsWith('filters.update_filter.rules.1.value:', $e->errors[1]);
            $this->assertStringStartsWith('filters.bypass_filter.match:', $e->errors[2]);
        }
    }
}
