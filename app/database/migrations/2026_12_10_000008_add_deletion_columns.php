<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_sync_states', function (Blueprint $table) {
            // Set when a completed full scan schedules the product for deletion.
            $table->timestamp('deletion_requested_at')->nullable();
            $table->foreignId('deletion_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            // Tombstone: archived in the store. Cleared if the product reappears.
            $table->timestamp('tombstoned_at')->nullable();

            $table->index(['integration_config_id', 'tombstoned_at']);
        });

        Schema::table('sync_runs', function (Blueprint $table) {
            $table->string('deletion_status', 30)->nullable()->after('deleted_count');
            $table->unsignedInteger('deletion_candidates')->default(0)->after('deletion_status');
            $table->json('deletion_report')->nullable()->after('deletion_candidates');
        });
    }

    public function down(): void
    {
        Schema::table('sync_runs', function (Blueprint $table) {
            $table->dropColumn(['deletion_status', 'deletion_candidates', 'deletion_report']);
        });

        Schema::table('product_sync_states', function (Blueprint $table) {
            $table->dropIndex(['integration_config_id', 'tombstoned_at']);
            $table->dropConstrainedForeignId('deletion_run_id');
            $table->dropColumn(['deletion_requested_at', 'tombstoned_at']);
        });
    }
};
