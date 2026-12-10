<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product master data of the mock ERP (the sync source).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('category', 100)->nullable()->index();
            $table->string('brand', 100)->nullable();
            $table->decimal('price', 12, 2);
            $table->char('currency', 3)->default('USD');
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->string('status', 20)->default('active')->index();
            // Raw ERP-specific fields (weight, dimensions, supplier codes, ...).
            $table->json('source_payload')->nullable();
            $table->timestamps();
            // Soft deletes, so removed products stay visible to a later
            // incremental sync (?include_deleted=1).
            $table->softDeletes();

            // Stable ordering for incremental pagination (updated_since + id).
            $table->index(['updated_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_products');
    }
};
