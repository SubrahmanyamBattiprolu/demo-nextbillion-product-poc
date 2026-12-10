<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_sync_states', function (Blueprint $table) {
            // The ERP's id for the product (remote identifier, no foreign key).
            $table->unsignedBigInteger('erp_product_id')->nullable()->after('sku');
            // The store's id for the product, once created there.
            $table->unsignedBigInteger('ecommerce_product_id')->nullable()->after('erp_product_id');
            $table->string('workflow_status', 20)->default('new')->after('ecommerce_product_id');
            // Latest product data from the ERP, and a counter that goes up
            // every time source_hash changes.
            $table->json('desired_payload')->nullable()->after('source_hash_changed_at');
            $table->unsignedBigInteger('desired_version')->default(0)->after('desired_payload');
            // desired_version of the data last pushed successfully.
            $table->unsignedBigInteger('synced_version')->nullable()->after('synced_hash');
            // Set while a SyncProductJob is waiting; used to coalesce jobs.
            $table->timestamp('queued_at')->nullable();
            // Held by the one job currently pushing this product.
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->foreignId('last_seen_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();

            $table->index(['integration_config_id', 'workflow_status']);
            $table->index(['integration_config_id', 'erp_product_id']);
        });

        Schema::table('sync_runs', function (Blueprint $table) {
            $table->timestamp('heartbeat_at')->nullable()->after('finished_at');
            $table->unsignedInteger('pages_fetched')->default(0)->after('heartbeat_at');
            $table->unsignedInteger('total_pages')->nullable()->after('pages_fetched');
            $table->unsignedInteger('expected_total')->nullable()->after('total_pages');
            $table->unsignedInteger('queued_count')->default(0)->after('total_fetched');
        });
    }

    public function down(): void
    {
        Schema::table('sync_runs', function (Blueprint $table) {
            $table->dropColumn(['heartbeat_at', 'pages_fetched', 'total_pages', 'expected_total', 'queued_count']);
        });

        Schema::table('product_sync_states', function (Blueprint $table) {
            $table->dropIndex(['integration_config_id', 'workflow_status']);
            $table->dropIndex(['integration_config_id', 'erp_product_id']);
            $table->dropConstrainedForeignId('last_seen_run_id');
            $table->dropColumn([
                'erp_product_id', 'ecommerce_product_id', 'workflow_status', 'desired_payload',
                'desired_version', 'synced_version', 'queued_at', 'lease_token', 'lease_expires_at',
                'last_seen_at', 'last_failed_at',
            ]);
        });
    }
};
