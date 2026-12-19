<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // TIER-1, D21: a unit's grosir tiers [{min_qty, unit_price}]; price_changes.tiers keeps their history.
    public function up(): void
    {
        Schema::table('product_units', function (Blueprint $table) {
            $table->jsonb('tiers')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('product_units', function (Blueprint $table) {
            $table->dropColumn('tiers');
        });
    }
};
