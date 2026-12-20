<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PROMO-1: percent in basis points, nominal in rupiah per base unit. In force while starts_at <= t < ends_at.
        Schema::create('promos', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('discount_type', 10);
            $table->bigInteger('discount_value');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });

        // Coverage links. A promo is deleted only when it has no sales; a deleted product or category leaves its promos.
        Schema::create('promo_products', function (Blueprint $table) {
            $table->foreignId('promo_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['promo_id', 'product_id']);
        });

        Schema::create('promo_categories', function (Blueprint $table) {
            $table->foreignId('promo_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->primary(['promo_id', 'category_id']);
        });

        DB::statement("ALTER TABLE promos
            ADD CONSTRAINT promos_discount_type CHECK (discount_type IN ('percent', 'nominal')),
            ADD CONSTRAINT promos_discount_value CHECK (discount_value > 0 AND (discount_type = 'nominal' OR discount_value <= 10000)),
            ADD CONSTRAINT promos_period CHECK (ends_at > starts_at)");

        DB::statement('ALTER TABLE sale_items
            ADD CONSTRAINT sale_items_promo FOREIGN KEY (promo_id) REFERENCES promos (id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sale_items DROP CONSTRAINT sale_items_promo');
        Schema::dropIfExists('promo_categories');
        Schema::dropIfExists('promo_products');
        Schema::dropIfExists('promos');
    }
};
