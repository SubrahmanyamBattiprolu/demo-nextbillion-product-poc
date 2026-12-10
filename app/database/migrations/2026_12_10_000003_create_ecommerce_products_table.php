<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog of the mock eCommerce store (the sync destination).
 * Removal is a hard delete, as in a typical storefront API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecommerce_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2);
            $table->char('currency', 3)->default('USD');
            $table->unsignedInteger('inventory_quantity')->default(0);
            $table->string('status', 20)->default('active')->index();
            // The last payload received through the mock API, as sent.
            $table->json('source_payload')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['updated_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_products');
    }
};
