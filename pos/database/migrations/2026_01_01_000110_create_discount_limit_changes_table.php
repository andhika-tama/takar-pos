<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PROMO-7, plan D9: the limit is a history, so an offline sale is checked against the limit at its sold_at.
        Schema::create('discount_limit_changes', function (Blueprint $table) {
            $table->id();
            $table->integer('limit_bp');
            $table->timestampTz('effective_at', 6);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index('effective_at');
        });
        DB::statement('ALTER TABLE discount_limit_changes ADD CONSTRAINT discount_limit_changes_limit_bp CHECK (limit_bp BETWEEN 0 AND 10000)');

        if (($current = DB::table('shop_settings')->value('max_manual_discount_bp')) !== null) {
            DB::table('discount_limit_changes')->insert(['limit_bp' => $current, 'effective_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::table('shop_settings', function (Blueprint $table) {
            $table->dropColumn('max_manual_discount_bp'); // drops its CHECK with it
        });
    }

    public function down(): void
    {
        Schema::table('shop_settings', function (Blueprint $table) {
            $table->integer('max_manual_discount_bp')->default(10000);
        });
        DB::statement('ALTER TABLE shop_settings ADD CONSTRAINT shop_settings_max_manual_discount_bp CHECK (max_manual_discount_bp BETWEEN 0 AND 10000)');
        DB::table('shop_settings')->update(['max_manual_discount_bp' => DB::table('discount_limit_changes')->orderByDesc('effective_at')->orderByDesc('id')->value('limit_bp') ?? 10000]);

        Schema::dropIfExists('discount_limit_changes');
    }
};
