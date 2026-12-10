<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('erp_product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ecommerce_product_id')->nullable()->constrained()->nullOnDelete();
            // Kept even when the product rows are gone.
            $table->string('sku', 64);
            $table->string('action', 20);
            $table->string('status', 20);
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('message')->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamps();

            // One log row per SKU and attempt within a run.
            $table->unique(['sync_run_id', 'sku', 'attempt']);
            $table->index(['sync_run_id', 'status']);
            $table->index(['sku', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_sync_logs');
    }
};
