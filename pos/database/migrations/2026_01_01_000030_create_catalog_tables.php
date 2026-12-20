<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestampsTz();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('lead_time_days')->nullable();
            $table->integer('min_order_qty')->default(1); // in the product's purchase unit
            $table->string('whatsapp', 20)->nullable(); // 62… digits
            $table->timestampsTz();
        });

        // Stock, on-order, cost and the threshold are in base units. Stock moves only through the ledger.
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('cost_price')->default(0);
            $table->integer('stock_on_hand')->default(0);
            $table->integer('on_order')->default(0);
            $table->integer('low_stock_threshold')->default(0);
            $table->unsignedBigInteger('purchase_unit_id')->nullable(); // null = the base unit
            $table->timestampTz('deactivated_at')->nullable(); // active when null
            $table->timestampsTz();
        });

        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('name', 20);
            $table->integer('factor');
            $table->bigInteger('sell_price');
            $table->string('barcode', 32)->nullable()->unique();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampsTz();
            // Factor unique per product, so exactly one base unit (factor 1) per product.
            $table->unique(['product_id', 'factor']);
            $table->unique(['id', 'product_id']); // target of products.purchase_unit_id
        });

        // One row at creation and one per sell-price change. tiers stays [] until grosir pricing.
        Schema::create('price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->bigInteger('sell_price');
            $table->jsonb('tiers')->default('[]');
            $table->timestampTz('effective_at', 6);
            $table->index(['product_unit_id', 'effective_at']);
        });

        DB::statement('ALTER TABLE suppliers
            ADD CONSTRAINT suppliers_lead_time_days CHECK (lead_time_days >= 0),
            ADD CONSTRAINT suppliers_min_order_qty CHECK (min_order_qty >= 1)');

        DB::statement('ALTER TABLE products
            ADD CONSTRAINT products_cost_price CHECK (cost_price >= 0),
            ADD CONSTRAINT products_stock_on_hand CHECK (stock_on_hand >= 0),
            ADD CONSTRAINT products_on_order CHECK (on_order >= 0),
            ADD CONSTRAINT products_low_stock_threshold CHECK (low_stock_threshold >= 0),
            ADD CONSTRAINT products_purchase_unit FOREIGN KEY (purchase_unit_id, id)
                REFERENCES product_units (id, product_id) ON DELETE RESTRICT');

        DB::statement('ALTER TABLE product_units
            ADD CONSTRAINT product_units_sell_price CHECK (sell_price >= 0),
            ADD CONSTRAINT product_units_factor CHECK (factor >= 1)');

        DB::statement('ALTER TABLE price_changes ADD CONSTRAINT price_changes_sell_price CHECK (sell_price >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_purchase_unit');
        Schema::dropIfExists('price_changes');
        Schema::dropIfExists('product_units');
        Schema::dropIfExists('products');
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('categories');
    }
};
