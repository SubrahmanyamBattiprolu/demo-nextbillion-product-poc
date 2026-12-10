<?php

namespace Tests\Unit\Sync;

use App\Enums\ErpProductStatus;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Filtering\ConditionReason;
use App\Sync\Filtering\FilterConfig;
use App\Sync\Filtering\ProductFilterService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductFilterServiceTest extends TestCase
{
    private const HASH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const HASH_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private ProductFilterService $service;

    protected function setUp(): void
    {
        $this->service = new ProductFilterService;
    }

    private const PRODUCT = [
        'sku' => 'ERP-0001',
        'name' => 'Desk Lamp',
        'status' => 'active',
        'price' => '19.90',
        'stock_quantity' => 7,
        'weight' => 1.5,
        'zero' => 0,
        'nothing' => null,
        'flag' => true,
        'code' => '007',
        'tags' => ['a', 'b'],
        'source_payload' => ['force_sync' => true, 'tier' => 'retail'],
    ];

    private function evaluateRule(string $field, string $operator, mixed $value, array $product = self::PRODUCT): array
    {
        $config = FilterConfig::fromArray(['update_filter' => ['rules' => [
            ['field' => $field, 'operator' => $operator, 'value' => $value],
        ]]]);
        $outcome = $this->service->evaluateCondition($config->updateFilter->rules[0], $product);

        return [$outcome->passed, $outcome->reason];
    }

    public static function conditionCases(): array
    {
        $m = ConditionReason::Matched;
        $n = ConditionReason::NotMatched;
        $missing = ConditionReason::MissingField;
        $type = ConditionReason::TypeMismatch;

        return [
            // equals / not_equals: strings
            'string equals' => ['status', 'equals', 'active', true, $m],
            'string equals is case-sensitive' => ['status', 'equals', 'Active', false, $n],
            'string equals is not trimmed' => ['status', 'equals', 'active ', false, $n],
            'string not_equals' => ['status', 'not_equals', 'inactive', true, $m],
            'string not_equals same' => ['status', 'not_equals', 'active', false, $n],
            'nested path' => ['source_payload.tier', 'equals', 'retail', true, $m],
            // equals: numbers (exact decimal when either side is a number)
            'numeric string equals number' => ['price', 'equals', 19.9, true, $m],
            'numeric string equals int-ish' => ['code', 'equals', 7, true, $m],
            'string vs string is not numeric' => ['code', 'equals', '7', false, $n],
            'int equals float' => ['stock_quantity', 'equals', 7.0, true, $m],
            'float equals' => ['weight', 'equals', 1.5, true, $m],
            'text never equals a number' => ['status', 'equals', 0, false, $n],
            'zero not_equals empty string' => ['zero', 'not_equals', '', true, $m],
            // equals: booleans (no juggling)
            'bool equals bool' => ['flag', 'equals', true, true, $m],
            'bool not equal to 1' => ['flag', 'equals', 1, false, $n],
            'bool not equal to "1"' => ['flag', 'equals', '1', false, $n],
            'zero not equal to false' => ['zero', 'equals', false, false, $n],
            // null (field present)
            'null equals null' => ['nothing', 'equals', null, true, $m],
            'null not_equals value' => ['nothing', 'not_equals', 'x', true, $m],
            'null not_equals null' => ['nothing', 'not_equals', null, false, $n],
            'value not equal to null' => ['status', 'equals', null, false, $n],
            'zero not equal to null' => ['zero', 'equals', null, false, $n],
            'null > 0 is a type mismatch' => ['nothing', '>', 0, false, $type],
            'null in list with null' => ['nothing', 'in', ['x', null], true, $m],
            'null not_in list without null' => ['nothing', 'not_in', ['x'], true, $m],
            // missing field: every operator fails
            'missing equals' => ['missing', 'equals', null, false, $missing],
            'missing not_equals' => ['missing', 'not_equals', 'x', false, $missing],
            'missing >' => ['missing', '>', 0, false, $missing],
            'missing in' => ['missing', 'in', ['x'], false, $missing],
            'missing not_in' => ['missing', 'not_in', ['x'], false, $missing],
            'missing nested' => ['source_payload.absent', 'equals', true, false, $missing],
            'path through scalar is missing' => ['status.x', 'equals', 'a', false, $missing],
            // ordering
            'numeric string >' => ['price', '>', 19, true, $m],
            'numeric string > exact' => ['price', '>', 19.89, true, $m],
            'numeric string > equal' => ['price', '>', 19.9, false, $n],
            'numeric string >= equal' => ['price', '>=', 19.9, true, $m],
            'int <' => ['stock_quantity', '<', 10, true, $m],
            'int <= equal' => ['stock_quantity', '<=', 7, true, $m],
            'int < equal' => ['stock_quantity', '<', 7, false, $n],
            'negative bound' => ['zero', '>', -1, true, $m],
            'leading zeros compare numerically' => ['code', '>', 6, true, $m],
            'text > number is a type mismatch' => ['status', '>', 1, false, $type],
            'bool > number is a type mismatch' => ['flag', '>=', 0, false, $type],
            // in / not_in
            'in' => ['status', 'in', ['active', 'inactive'], true, $m],
            'in no match' => ['status', 'in', ['inactive'], false, $n],
            'in with number' => ['price', 'in', [10, 19.9], true, $m],
            'in mixed types, no juggling' => ['flag', 'in', [1, '1', 'true'], false, $n],
            'not_in' => ['status', 'not_in', ['discontinued'], true, $m],
            'not_in containing value' => ['status', 'not_in', ['active'], false, $n],
            // arrays/objects in the product are never compared
            'list equals' => ['tags', 'equals', 'a', false, $type],
            'list not_equals' => ['tags', 'not_equals', 'a', false, $type],
            'list in' => ['tags', 'in', ['a'], false, $type],
            'object not_in' => ['source_payload', 'not_in', ['x'], false, $type],
        ];
    }

    #[DataProvider('conditionCases')]
    public function test_condition(string $field, string $operator, mixed $value, bool $passed, ConditionReason $reason): void
    {
        $this->assertSame([$passed, $reason], $this->evaluateRule($field, $operator, $value));
    }

    public function test_enum_values_in_the_product_are_compared_by_value(): void
    {
        $this->assertSame(
            [true, ConditionReason::Matched],
            $this->evaluateRule('status', 'equals', 'active', ['status' => ErpProductStatus::Active]),
        );
    }

    public function test_config_values_are_compared_literally_never_executed(): void
    {
        $product = ['name' => 'phpinfo', 'code' => 'system'];

        $this->assertSame([true, ConditionReason::Matched], $this->evaluateRule('name', 'equals', 'phpinfo', $product));
        $this->assertSame([false, ConditionReason::NotMatched], $this->evaluateRule('code', 'equals', 'system("id")', $product));
        $this->assertSame([false, ConditionReason::NotMatched], $this->evaluateRule('name', 'equals', '{{ name }}', $product));
    }

    public function test_group_all_and_any_report_every_rule(): void
    {
        $rules = [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'active'],
            ['field' => 'price', 'operator' => '>', 'value' => 100],
            ['field' => 'missing', 'operator' => 'equals', 'value' => 1],
        ];

        $all = $this->service->evaluate(FilterConfig::fromArray(['update_filter' => ['match' => 'all', 'rules' => $rules]])->updateFilter, self::PRODUCT);
        $any = $this->service->evaluate(FilterConfig::fromArray(['update_filter' => ['match' => 'any', 'rules' => $rules]])->updateFilter, self::PRODUCT);

        $this->assertFalse($all->passed);
        $this->assertTrue($any->passed);
        $this->assertCount(3, $all->outcomes, 'no short-circuit');
        $this->assertSame(
            [
                ['rule' => 'price > 100', 'passed' => false, 'reason' => 'not_matched'],
                ['rule' => 'missing equals 1', 'passed' => false, 'reason' => 'missing_field'],
            ],
            array_map(fn ($o) => $o->toArray(), $all->failed()),
        );
    }

    // ----- decisions -----------------------------------------------------

    private static function exampleFilters(): FilterConfig
    {
        return FilterConfig::fromArray([
            'create_policy' => ['match' => 'all', 'rules' => [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'active'],
                ['field' => 'stock_quantity', 'operator' => '>', 'value' => 0],
            ]],
            'update_filter' => ['match' => 'all', 'rules' => [
                ['field' => 'status', 'operator' => 'in', 'value' => ['active', 'inactive']],
                ['field' => 'price', 'operator' => '>=', 'value' => 1],
            ]],
            'bypass_filter' => ['match' => 'any', 'rules' => [
                ['field' => 'source_payload.force_sync', 'operator' => 'equals', 'value' => true],
            ]],
        ]);
    }

    /**
     * product, synced hash, expected decision, reason, bypassed.
     * The source hash is always HASH_A; HASH_B means "changed since last push".
     */
    public static function decisionTable(): array
    {
        $p = fn (array $o = []) => array_replace(['status' => 'active', 'stock_quantity' => 5, 'price' => '20.00'], $o);

        return [
            'new, passes create policy' => [$p(), null, SyncDecision::Create, 'create_policy_passed', false],
            'new, out of stock' => [$p(['stock_quantity' => 0]), null, SyncDecision::SkipCreate, 'create_policy_rejected', false],
            'new, inactive' => [$p(['status' => 'inactive']), null, SyncDecision::SkipCreate, 'create_policy_rejected', false],
            'new, stock missing' => [['status' => 'active'], null, SyncDecision::SkipCreate, 'create_policy_rejected', false],
            'new, bypass does not apply to creates' => [$p(['stock_quantity' => 0, 'source_payload' => ['force_sync' => true]]), null, SyncDecision::SkipCreate, 'create_policy_rejected', false],
            'unchanged' => [$p(), self::HASH_A, SyncDecision::SkipUnchanged, 'unchanged', false],
            'unchanged wins over bypass' => [$p(['source_payload' => ['force_sync' => true]]), self::HASH_A, SyncDecision::SkipUnchanged, 'unchanged', false],
            'unchanged even if filters would reject' => [$p(['status' => 'discontinued']), self::HASH_A, SyncDecision::SkipUnchanged, 'unchanged', false],
            'changed, passes update filter' => [$p(), self::HASH_B, SyncDecision::Update, 'update_filter_passed', false],
            'changed, inactive still updates' => [$p(['status' => 'inactive', 'stock_quantity' => 0]), self::HASH_B, SyncDecision::Update, 'update_filter_passed', false],
            'changed, discontinued is deferred' => [$p(['status' => 'discontinued']), self::HASH_B, SyncDecision::DeferUpdate, 'update_filter_rejected', false],
            'changed, zero price is deferred' => [$p(['price' => '0.00']), self::HASH_B, SyncDecision::DeferUpdate, 'update_filter_rejected', false],
            'changed, price missing is deferred' => [['status' => 'active'], self::HASH_B, SyncDecision::DeferUpdate, 'update_filter_rejected', false],
            'changed, bypass overrides update filter' => [$p(['price' => '0.00', 'source_payload' => ['force_sync' => true]]), self::HASH_B, SyncDecision::Update, 'bypass_filter_matched', true],
            'changed, bypass flag false' => [$p(['price' => '0.00', 'source_payload' => ['force_sync' => false]]), self::HASH_B, SyncDecision::DeferUpdate, 'update_filter_rejected', false],
            'changed, bypass flag "true" string' => [$p(['price' => '0.00', 'source_payload' => ['force_sync' => 'true']]), self::HASH_B, SyncDecision::DeferUpdate, 'update_filter_rejected', false],
            'changed, bypass matches and update passes' => [$p(['source_payload' => ['force_sync' => true]]), self::HASH_B, SyncDecision::Update, 'bypass_filter_matched', true],
        ];
    }

    #[DataProvider('decisionTable')]
    public function test_decision(array $product, ?string $syncedHash, SyncDecision $expected, string $reason, bool $bypassed): void
    {
        $decision = $this->service->decide($product, self::HASH_A, $syncedHash, self::exampleFilters());

        $this->assertSame($expected, $decision->decision);
        $this->assertSame($reason, $decision->reason);
        $this->assertSame($bypassed, $decision->bypassed);
        $this->assertSame(self::HASH_A, $decision->sourceHash);
        $this->assertSame($syncedHash, $decision->syncedHash);
        $this->assertSame($expected !== SyncDecision::SkipUnchanged, $decision->hasPendingChanges());
        $this->assertSame(in_array($expected, [SyncDecision::Create, SyncDecision::Update], true), $decision->decision->pushes());
    }

    public function test_without_filters_everything_is_created_or_updated(): void
    {
        $none = FilterConfig::fromArray(null);
        $product = ['status' => 'discontinued'];

        $this->assertSame('no_create_policy', $this->service->decide($product, self::HASH_A, null, $none)->reason);
        $this->assertSame('no_update_filter', $this->service->decide($product, self::HASH_A, self::HASH_B, $none)->reason);
        $this->assertSame(SyncDecision::SkipUnchanged, $this->service->decide($product, self::HASH_A, self::HASH_A, $none)->decision);
    }

    public function test_empty_groups(): void
    {
        $config = FilterConfig::fromArray([
            'create_policy' => ['match' => 'any', 'rules' => []],
            'update_filter' => ['match' => 'any', 'rules' => []],
            'bypass_filter' => ['match' => 'all', 'rules' => []],
        ]);

        // Empty create/update groups allow everything, whatever "match" says;
        // an empty bypass group never bypasses.
        $create = $this->service->decide([], self::HASH_A, null, $config);
        $update = $this->service->decide([], self::HASH_A, self::HASH_B, $config);

        $this->assertSame([SyncDecision::Create, 'no_create_policy'], [$create->decision, $create->reason]);
        $this->assertSame([SyncDecision::Update, 'no_update_filter', false], [$update->decision, $update->reason, $update->bypassed]);
    }

    public function test_deferred_decision_explains_the_failed_rules(): void
    {
        $decision = $this->service->decide(['status' => 'discontinued', 'price' => '5'], self::HASH_A, self::HASH_B, self::exampleFilters());

        $this->assertSame(
            [['rule' => 'status in ["active","inactive"]', 'passed' => false, 'reason' => 'not_matched']],
            array_map(fn ($o) => $o->toArray(), $decision->evaluation->failed()),
        );
        $this->assertSame('defer_update', $decision->toArray()['decision']);
    }

    public function test_decisions_are_deterministic(): void
    {
        $product = ['status' => 'active', 'price' => '0.5'];
        $first = $this->service->decide($product, self::HASH_A, self::HASH_B, self::exampleFilters())->toArray();

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($first, $this->service->decide($product, self::HASH_A, self::HASH_B, self::exampleFilters())->toArray());
        }
    }

    public static function invalidHashes(): array
    {
        return [['abc', null], [strtoupper(self::HASH_A), null], [self::HASH_A, 'not-a-hash']];
    }

    #[DataProvider('invalidHashes')]
    public function test_invalid_hashes_are_rejected(string $source, ?string $synced): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->decide([], $source, $synced, FilterConfig::fromArray(null));
    }
}
