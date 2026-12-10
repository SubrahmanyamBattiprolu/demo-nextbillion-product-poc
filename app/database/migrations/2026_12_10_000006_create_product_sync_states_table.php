<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per integration and SKU: the hash last seen in the source and the hash last
 * pushed successfully to the destination, kept separate so that skipped,
 * deferred or failed changes stay pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_sync_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_config_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 64);
            $table->char('source_hash', 64)->nullable();
            $table->timestamp('source_hash_changed_at')->nullable();
            $table->char('synced_hash', 64)->nullable();
            $table->timestamp('synced_at')->nullable();
            // source_hash !== synced_hash, maintained by the model for querying.
            $table->boolean('is_pending')->default(false);
            $table->string('last_decision', 30)->nullable();
            $table->string('last_decision_reason', 64)->nullable();
            $table->timestamp('last_decided_at')->nullable();
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->foreignId('last_sync_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['integration_config_id', 'sku']);
            $table->index(['integration_config_id', 'is_pending']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_sync_states');
    }
};
