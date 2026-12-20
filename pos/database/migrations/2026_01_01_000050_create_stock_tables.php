<?php

use App\Support\InsertOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestampsTz();
        });

        // quantity in the received unit; unit_cost per that unit.
        Schema::create('purchase_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->integer('quantity');
            $table->integer('unit_factor'); // the unit's factor when received; factors may be edited later
            $table->bigInteger('unit_cost');
        });

        // STK-1: the ledger. quantity is signed, in base units; products.stock_on_hand = SUM(quantity).
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->integer('quantity');
            $table->string('type', 20);
            $table->string('reason')->nullable();
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['product_id', 'id']);
        });

        DB::statement('ALTER TABLE purchase_receipt_items
            ADD CONSTRAINT purchase_receipt_items_quantity CHECK (quantity >= 1),
            ADD CONSTRAINT purchase_receipt_items_unit_factor CHECK (unit_factor >= 1),
            ADD CONSTRAINT purchase_receipt_items_unit_cost CHECK (unit_cost >= 0)');

        DB::statement("ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_quantity CHECK (quantity <> 0),
            ADD CONSTRAINT stock_movements_type CHECK (type IN ('sale', 'purchase', 'adjustment', 'return', 'sync_gap'))");

        InsertOnly::attach('stock_movements');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('purchase_receipt_items');
        Schema::dropIfExists('purchase_receipts');
    }
};
