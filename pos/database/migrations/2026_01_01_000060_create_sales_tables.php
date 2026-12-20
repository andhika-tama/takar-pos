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
        // SELL-3..SELL-7, plan D4/D7/D10. Money is rupiah, rates basis points. A sale is never edited.
        Schema::create('sales', function (Blueprint $table) {
            $table->id(); // shown as TRX- + six digits
            $table->uuid('checkout_key')->unique();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->uuid('device_id')->nullable(); // null = online; offline sync (Task 26) sets it
            $table->timestampTz('sold_at'); // device time for offline sales, else = received_at
            $table->timestampTz('received_at');
            $table->boolean('clock_flagged')->default(false); // sold_at replaced by received_at (D10)
            $table->bigInteger('gross_total');
            $table->bigInteger('item_discount_total');
            $table->string('transaction_discount_type', 10)->nullable(); // percent, nominal; null = none
            $table->bigInteger('transaction_discount_value')->nullable(); // basis points or rupiah, as entered
            $table->bigInteger('transaction_discount_amount');
            $table->bigInteger('net_total');
            $table->integer('tax_rate_bp');
            $table->bigInteger('tax_amount');
            $table->bigInteger('grand_total');
            $table->timestampTz('created_at')->useCurrent();
            $table->index('sold_at');
        });

        // Each line keeps what it was sold as (SELL-6, UNIT-6). quantity in the sold unit; cost per base unit.
        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->string('product_name');
            $table->string('unit_name', 20);
            $table->integer('unit_factor');
            $table->integer('quantity');
            $table->integer('base_quantity');
            $table->bigInteger('unit_price');
            $table->string('price_source', 10); // normal, tier, promo
            $table->bigInteger('unit_cost');
            $table->string('manual_discount_type', 10)->nullable(); // percent, nominal; null = none
            $table->bigInteger('manual_discount_value')->nullable();
            $table->bigInteger('item_discount'); // manual or promo discount in rupiah
            $table->unsignedBigInteger('promo_id')->nullable(); // promos arrive with Task 19
            $table->string('promo_name')->nullable();
            $table->bigInteger('transaction_discount_share');
            $table->bigInteger('net_total');
            $table->bigInteger('tax_share');
            $table->index('sale_id');
            $table->index('product_id');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->string('method', 10);
            $table->bigInteger('amount_tendered');
            $table->bigInteger('change_amount');
            $table->boolean('qris_confirmed')->default(false);
            $table->string('qris_reference', 32)->nullable();
            $table->unique('sale_id');
        });

        DB::statement("ALTER TABLE sales
            ADD CONSTRAINT sales_money CHECK (gross_total >= 0 AND item_discount_total >= 0 AND transaction_discount_amount >= 0
                AND net_total >= 0 AND tax_amount >= 0 AND grand_total >= 0),
            ADD CONSTRAINT sales_tax_rate_bp CHECK (tax_rate_bp BETWEEN 0 AND 10000),
            ADD CONSTRAINT sales_transaction_discount CHECK (
                (transaction_discount_type IS NULL AND transaction_discount_value IS NULL)
                OR (transaction_discount_type IN ('percent', 'nominal') AND transaction_discount_value >= 0))");

        DB::statement("ALTER TABLE sale_items
            ADD CONSTRAINT sale_items_quantity CHECK (quantity > 0 AND unit_factor >= 1 AND base_quantity = quantity * unit_factor),
            ADD CONSTRAINT sale_items_price_source CHECK (price_source IN ('normal', 'tier', 'promo')),
            ADD CONSTRAINT sale_items_money CHECK (unit_price >= 0 AND unit_cost >= 0 AND item_discount >= 0
                AND transaction_discount_share >= 0 AND net_total >= 0 AND tax_share >= 0),
            ADD CONSTRAINT sale_items_manual_discount CHECK (
                (manual_discount_type IS NULL AND manual_discount_value IS NULL)
                OR (manual_discount_type IN ('percent', 'nominal') AND manual_discount_value >= 0))");

        DB::statement("ALTER TABLE payments
            ADD CONSTRAINT payments_method CHECK (method IN ('tunai', 'qris')),
            ADD CONSTRAINT payments_money CHECK (amount_tendered >= 0 AND change_amount >= 0),
            ADD CONSTRAINT payments_qris_confirmed CHECK (method <> 'qris' OR qris_confirmed)");

        foreach (['sales', 'sale_items', 'payments'] as $table) {
            InsertOnly::attach($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
    }
};
