<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_configs', function (Blueprint $table) {
            // HMAC secret for inbound ERP webhooks (stored encrypted).
            $table->text('webhook_secret')->nullable();
            // Incremental sync cursor: the last (updated_at, id) fully processed.
            $table->timestamp('sync_cursor_updated_at')->nullable();
            $table->unsignedBigInteger('sync_cursor_id')->nullable();
        });

        // Monotonic ticket taken before every ERP read (scan page, feed page,
        // webhook re-fetch). Orders observations without trusting any clock.
        Schema::create('sync_observation_sequence', function (Blueprint $table) {
            $table->id();
        });

        Schema::table('product_sync_states', function (Blueprint $table) {
            // Ticket of the ERP read the current source state comes from. A read
            // that started earlier never overwrites one that started later.
            $table->unsignedBigInteger('source_observed_seq')->nullable();
            // ERP updated_at of that observation (informational).
            $table->timestamp('source_updated_at')->nullable();
            // Set when the latest observation says the ERP deleted the product.
            $table->timestamp('source_deleted_at')->nullable();
        });

        Schema::table('sync_runs', function (Blueprint $table) {
            // Incremental runs: the cursor they started from and reached.
            $table->json('cursor')->nullable();
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_config_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 100);
            $table->string('type', 40);
            $table->string('sku', 64);
            $table->timestamp('occurred_at')->nullable();
            $table->json('payload');
            // received → processing → processed | ignored | failed
            $table->string('status', 20)->default('received');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->foreignId('sync_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            // Each event is stored and processed once per integration.
            $table->unique(['integration_config_id', 'event_id']);
            $table->index(['integration_config_id', 'status']);
            $table->index(['integration_config_id', 'sku']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::table('sync_runs', fn (Blueprint $table) => $table->dropColumn('cursor'));
        Schema::table('product_sync_states', fn (Blueprint $table) => $table->dropColumn(['source_observed_seq', 'source_updated_at', 'source_deleted_at']));
        Schema::dropIfExists('sync_observation_sequence');
        Schema::table('integration_configs', fn (Blueprint $table) => $table->dropColumn(['webhook_secret', 'sync_cursor_updated_at', 'sync_cursor_id']));
    }
};
