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
        // OFF-12: the sale's cashier was deactivated before it synced. ADD COLUMN fires no row trigger.
        Schema::table('sales', function (Blueprint $table) {
            $table->boolean('cashier_flagged')->default(false);
        });

        // OFF-8, REV-2: an offline sale took more than was on hand; open until the Owner enters counted stock.
        Schema::create('stock_gaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('device_id')->constrained()->restrictOnDelete();
            $table->integer('quantity_short'); // base units
            $table->string('status', 10)->default('open');
            $table->integer('counted_stock')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
            $table->index('status');
        });

        // OFF-9: a refused offline sale, kept as evidence and so a resend gets the same answer. Insert-only.
        Schema::create('rejected_syncs', function (Blueprint $table) {
            $table->id();
            $table->uuid('checkout_key')->unique();
            $table->foreignUuid('device_id')->constrained()->restrictOnDelete();
            $table->jsonb('payload');
            $table->string('reason_code', 20);
            $table->timestampTz('received_at');
        });

        DB::statement("ALTER TABLE stock_gaps
            ADD CONSTRAINT stock_gaps_quantity_short CHECK (quantity_short > 0),
            ADD CONSTRAINT stock_gaps_status CHECK (status IN ('open', 'closed'))");
        DB::statement("ALTER TABLE rejected_syncs
            ADD CONSTRAINT rejected_syncs_reason_code CHECK (reason_code IN ('price_mismatch', 'promo_mismatch', 'discount_limit', 'unknown_product', 'invalid_payload'))");

        InsertOnly::attach('rejected_syncs');
    }

    public function down(): void
    {
        Schema::dropIfExists('rejected_syncs');
        Schema::dropIfExists('stock_gaps');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('cashier_flagged');
        });
    }
};
