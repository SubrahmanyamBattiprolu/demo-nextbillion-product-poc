<?php

namespace App\Sync\Push;

use App\Enums\SyncAction;
use App\Models\IntegrationConfig;
use App\Sync\Contracts\StoreProductDestination;
use App\Sync\Exceptions\SyncPushException;
use App\Sync\SyncSettings;
use Throwable;

/**
 * Pushes one product (integration + SKU) to the store.
 *
 * Each push re-reads the latest desired state from product_sync_states, so a
 * queued job always pushes the newest ERP data and re-applies the filters.
 *
 *  1. Claim (ProductClaimer; short transaction, row locked): if another job holds the lease,
 *     release this job and try later (not counted as a failure). Otherwise
 *     decide; if nothing needs pushing, record the outcome and stop; else
 *     take the lease and note the version and hash being pushed.
 *  2. Push over HTTP. No transaction is open.
 *  3. Complete (PushResultRecorder; short transaction, row locked): only if this job still holds
 *     the lease, and only moving forward: synced_hash/synced_version are set
 *     only if the pushed version is newer than the synced one. If the source
 *     changed during the push, the product stays pending and is queued again.
 *     If the lease was lost, nothing is recorded as synced; a forced re-push
 *     of the latest state is queued instead.
 *
 * Retries: timeouts, 408, 429 and 5xx are retried with exponential backoff
 * up to max_attempts failures per product (counted in the database, reset on
 * success or when the ERP data changes); other 4xx fail at once.
 */
final class ProductPushService
{
    public function __construct(
        private readonly ProductClaimer $claimer,
        private readonly StoreProductDestination $store,
        private readonly PushResultRecorder $recorder,
    ) {}

    /** @throws Throwable an unexpected error, after the product was given back */
    public function push(PushTarget $target): PushOutcome
    {
        $config = IntegrationConfig::find($target->integrationConfigId);
        if ($config === null) {
            return PushOutcome::done();
        }
        $settings = SyncSettings::for($config);

        $claim = $this->claimer->claim($target, $config, $settings);

        if ($claim === UnclaimedReason::Busy) {
            return PushOutcome::retryAfter($settings->leaseWaitSeconds);
        }
        if ($claim instanceof UnclaimedReason) {
            return PushOutcome::done(); // missing or settled without a push
        }

        $payload = [];
        try {
            $payload = $this->store->payload($claim->action, $claim->product);
            $result = $this->store->push($config, $claim->action, $target->sku, $payload, $settings);
        } catch (SyncPushException $e) {
            return $this->recorder->recordFailure($target, $claim, $e, $payload, $settings);
        } catch (Throwable $e) {
            $this->recorder->releaseLease($target, $claim->token);

            throw $e;
        }

        $claim->action === SyncAction::Delete
            ? $this->recorder->completeDeletion($target, $claim, $result)
            : $this->recorder->completePush($target, $claim, $result, $payload);

        return PushOutcome::done();
    }
}
