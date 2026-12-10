<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_sync_states', function (Blueprint $table) {
            // Automatic re-queues of a failed product since its last success or
            // ERP change. At retry.max_automatic_rounds it needs a manual retry.
            $table->unsignedSmallInteger('retry_rounds')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('product_sync_states', fn (Blueprint $table) => $table->dropColumn('retry_rounds'));
    }
};
