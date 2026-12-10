<?php

namespace Tests\Feature\Sync;

use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Filtering\ProductFilterService;
use App\Sync\Hashing\ProductHashService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ProductSyncStateTest extends TestCase
{
    use RefreshDatabase;

    private IntegrationConfig $config;

    private ProductHashService $hasher;

    private ProductFilterService $filter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = IntegrationConfig::factory()->create();
        $this->hasher = new ProductHashService;
        $this->filter = new ProductFilterService;
    }

    private function product(array $overrides = []): array
    {
        return array_replace([
            'sku' => 'ERP-0001', 'name' => 'Desk Lamp', 'description' => null, 'category' => 'home',
            'brand' => 'Lumo', 'price' => '19.90', 'currency' => 'USD', 'stock_quantity' => 7,
            'status' => 'active', 'source_payload' => ['warehouse' => 'WH-EAST'],
        ], $overrides);
    }

    /** One evaluation, as the sync will do it: hash, decide, record. */
    private function evaluate(array $product, ?SyncRun $run = null): array
    {
        $state = ProductSyncState::firstOrCreate(['integration_config_id' => $this->config->id, 'sku' => $product['sku']]);
        $hash = $this->hasher->hash($product, $this->config->hashConfig());
        $decision = $this->filter->decide($product, $hash, $state->synced_hash, $this->config->filterConfig());
        $state->recordDecision($decision, $run);

        return [$state->fresh(), $decision, $hash];
    }

    public function test_new_state_is_pending_until_synced(): void
    {
        [$state, $decision, $hash] = $this->evaluate($this->product());

        $this->assertSame(SyncDecision::Create, $decision->decision);
        $this->assertSame($hash, $state->source_hash);
        $this->assertNull($state->synced_hash);
        $this->assertTrue($state->is_pending);
        $this->assertSame('create', $state->last_decision);

        $state->markSynced($hash);

        $this->assertSame($hash, $state->fresh()->synced_hash);
        $this->assertFalse($state->fresh()->is_pending);
        $this->assertSame(SyncDecision::SkipUnchanged, $this->evaluate($this->product())[1]->decision);
    }

    public function test_a_deferred_update_stays_pending_and_is_reconsidered(): void
    {
        [$state, , $syncedHash] = $this->evaluate($this->product());
        $state->markSynced($syncedHash);

        // Run 2: the ERP sets the price to 0; update_filter (price >= 1) rejects it.
        [$state, $decision] = $this->evaluate($this->product(['price' => '0.00']));
        $this->assertSame(SyncDecision::DeferUpdate, $decision->decision);
        $this->assertSame($syncedHash, $state->synced_hash, 'a deferred update is not recorded as synced');
        $this->assertTrue($state->is_pending);
        $this->assertSame('update_filter_rejected', $state->last_decision_reason);

        // Run 3: nothing changed in the ERP. Still pending, still deferred, not "unchanged".
        [$state, $decision] = $this->evaluate($this->product(['price' => '0.00']));
        $this->assertSame(SyncDecision::DeferUpdate, $decision->decision);
        $this->assertTrue($state->is_pending);

        // Run 4: the ERP fixes the price. The change goes out.
        [$state, $decision, $hash] = $this->evaluate($this->product(['price' => '18.00']));
        $this->assertSame(SyncDecision::Update, $decision->decision);
        $state->markSynced($hash);
        $this->assertFalse($state->fresh()->is_pending);
    }

    public function test_a_deferred_change_that_is_reverted_becomes_unchanged(): void
    {
        [$state, , $syncedHash] = $this->evaluate($this->product());
        $state->markSynced($syncedHash);

        $this->evaluate($this->product(['status' => 'discontinued']));
        [$state, $decision] = $this->evaluate($this->product());

        $this->assertSame(SyncDecision::SkipUnchanged, $decision->decision);
        $this->assertFalse($state->is_pending);
    }

    public function test_a_failed_update_is_not_recorded_as_synced(): void
    {
        [$state, , $syncedHash] = $this->evaluate($this->product());
        $state->markSynced($syncedHash);

        $run = SyncRun::factory()->for($this->config)->create();
        [$state, $decision] = $this->evaluate($this->product(['stock_quantity' => 3]), $run);
        $this->assertSame(SyncDecision::Update, $decision->decision);

        $state->markFailed('HTTP 503: Simulated destination failure', $run);
        $state->markFailed(str_repeat('x', 5000), $run);

        $state->refresh();
        $this->assertSame($syncedHash, $state->synced_hash);
        $this->assertTrue($state->is_pending);
        $this->assertSame(2, $state->failed_attempts);
        $this->assertSame(ProductSyncState::MAX_ERROR_LENGTH, mb_strlen($state->last_error));
        $this->assertTrue($state->lastSyncRun->is($run));

        // Next run: same source data, still an update.
        $this->assertSame(SyncDecision::Update, $this->evaluate($this->product(['stock_quantity' => 3]))[1]->decision);
    }

    public function test_a_failed_create_is_retried_as_a_create(): void
    {
        [$state] = $this->evaluate($this->product());
        $state->markFailed('timeout');

        $this->assertSame(SyncDecision::Create, $this->evaluate($this->product())[1]->decision);
    }

    public function test_a_rejected_create_stays_pending(): void
    {
        [$state, $decision] = $this->evaluate($this->product(['stock_quantity' => 0]));

        $this->assertSame(SyncDecision::SkipCreate, $decision->decision);
        $this->assertNull($state->synced_hash);
        $this->assertTrue($state->is_pending);
        $this->assertSame(SyncDecision::Create, $this->evaluate($this->product(['stock_quantity' => 4]))[1]->decision);
    }

    public function test_success_clears_failures(): void
    {
        [$state, , $hash] = $this->evaluate($this->product());
        $state->markFailed('boom');
        $state->markSynced($hash);

        $this->assertSame(0, $state->fresh()->failed_attempts);
        $this->assertNull($state->fresh()->last_error);
    }

    public function test_pushing_an_older_hash_leaves_the_newer_change_pending(): void
    {
        [$state, , $pushedHash] = $this->evaluate($this->product());
        // The ERP changes while the push is in flight.
        [$state] = $this->evaluate($this->product(['name' => 'Desk Lamp v2']));
        $state->markSynced($pushedHash);

        $this->assertSame($pushedHash, $state->fresh()->synced_hash);
        $this->assertTrue($state->fresh()->is_pending);
    }

    public function test_ignored_fields_do_not_create_pending_changes(): void
    {
        [$state, , $hash] = $this->evaluate($this->product());
        $state->markSynced($hash);

        [$state, $decision] = $this->evaluate($this->product(['source_payload' => ['warehouse' => 'WH-WEST']]));

        $this->assertSame(SyncDecision::SkipUnchanged, $decision->decision);
        $this->assertFalse($state->is_pending);
    }

    public function test_synced_hash_cannot_be_mass_assigned(): void
    {
        $state = ProductSyncState::create([
            'integration_config_id' => $this->config->id, 'sku' => 'ERP-0001',
            'synced_hash' => str_repeat('a', 64), 'source_hash' => str_repeat('a', 64), 'is_pending' => true,
        ]);

        $this->assertNull($state->fresh()->synced_hash);
        $this->assertNull($state->fresh()->source_hash);
        $this->assertFalse($state->fresh()->is_pending);
    }

    public function test_a_stale_decision_is_refused(): void
    {
        [$state, $decision, $hash] = $this->evaluate($this->product());
        $state->markSynced($hash);

        $this->expectException(InvalidArgumentException::class);
        $state->recordDecision($decision); // made when synced_hash was still null
    }

    public function test_invalid_hashes_are_refused(): void
    {
        $state = ProductSyncState::create(['integration_config_id' => $this->config->id, 'sku' => 'ERP-0001']);

        $this->expectException(InvalidArgumentException::class);
        $state->markSynced('not-a-hash');
    }

    public function test_recording_the_same_source_hash_keeps_its_timestamp(): void
    {
        $state = ProductSyncState::create(['integration_config_id' => $this->config->id, 'sku' => 'ERP-0001']);
        $state->recordSourceHash(str_repeat('a', 64));
        $changedAt = $state->source_hash_changed_at;

        $this->travel(1)->hours();
        $state->recordSourceHash(str_repeat('a', 64));
        $this->assertTrue($state->fresh()->source_hash_changed_at->eq($changedAt));

        $state->recordSourceHash(str_repeat('b', 64));
        $this->assertTrue($state->fresh()->source_hash_changed_at->gt($changedAt));
    }

    public function test_one_state_per_config_and_sku(): void
    {
        ProductSyncState::create(['integration_config_id' => $this->config->id, 'sku' => 'ERP-0001']);
        ProductSyncState::create(['integration_config_id' => IntegrationConfig::factory()->create()->id, 'sku' => 'ERP-0001']);

        $this->assertSame(1, $this->config->syncStates()->count());

        $this->expectException(UniqueConstraintViolationException::class);
        ProductSyncState::create(['integration_config_id' => $this->config->id, 'sku' => 'ERP-0001']);
    }
}
