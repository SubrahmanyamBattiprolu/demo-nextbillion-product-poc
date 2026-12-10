<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_configs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('erp_base_url');
            $table->string('ecommerce_base_url');
            // e.g. {"statuses": ["active"], "categories": ["audio"], "min_stock": 0}
            $table->json('filters')->nullable();
            // e.g. {"page_size": 10, "timeout_seconds": 10, "max_attempts": 3}
            $table->json('settings')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('last_successful_sync_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_configs');
    }
};
