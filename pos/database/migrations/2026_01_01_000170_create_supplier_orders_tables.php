<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // ORD-1, ORD-3: one draft per supplier, quantities in whole purchase units. `ordered` is final.
    public function up(): void
    {
        Schema::create('supplier_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('ordered_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('supplier_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete(); // the purchase unit
            $table->integer('quantity');
            $table->unique(['supplier_order_id', 'product_unit_id']);
        });

        DB::statement("ALTER TABLE supplier_orders ADD CONSTRAINT supplier_orders_status CHECK (status IN ('draft', 'ordered'))");
        // One draft per supplier, even under a double submit.
        DB::statement("CREATE UNIQUE INDEX supplier_orders_one_draft ON supplier_orders (supplier_id) WHERE status = 'draft'");
        DB::statement('ALTER TABLE supplier_order_items ADD CONSTRAINT supplier_order_items_quantity CHECK (quantity >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_order_items');
        Schema::dropIfExists('supplier_orders');
    }
};
