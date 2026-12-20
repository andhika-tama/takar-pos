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
        // COR-1..COR-3: a correction sits beside a sale; the sale itself is never changed.
        Schema::create('sale_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->string('type', 10); // void, return
            $table->text('reason');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->bigInteger('refund_total'); // rupiah paid back from the drawer in cash
            $table->timestampTz('created_at')->useCurrent();
            $table->index('sale_id');
            $table->index('created_at');
        });

        Schema::create('sale_correction_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_correction_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $table->integer('quantity'); // in the sale line's unit
            $table->integer('base_quantity'); // quantity x the line's unit_factor, what went back into stock
            $table->bigInteger('net_amount');
            $table->bigInteger('tax_amount');
            $table->index('sale_correction_id');
            $table->index('sale_item_id');
        });

        DB::statement("ALTER TABLE sale_corrections
            ADD CONSTRAINT sale_corrections_type CHECK (type IN ('void', 'return')),
            ADD CONSTRAINT sale_corrections_refund CHECK (refund_total >= 0)");
        DB::statement('ALTER TABLE sale_correction_items
            ADD CONSTRAINT sale_correction_items_quantity CHECK (quantity > 0 AND base_quantity > 0),
            ADD CONSTRAINT sale_correction_items_money CHECK (net_amount >= 0 AND tax_amount >= 0)');

        foreach (['sale_corrections', 'sale_correction_items'] as $table) {
            InsertOnly::attach($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_correction_items');
        Schema::dropIfExists('sale_corrections');
    }
};
