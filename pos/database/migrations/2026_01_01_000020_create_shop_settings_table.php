<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row (id 1), seeded below, so no page view or audit entry creates it. Rates are basis points.
        Schema::create('shop_settings', function (Blueprint $table) {
            $table->id();
            $table->string('business_name', 100);
            $table->string('address')->nullable();
            $table->string('time_zone')->default('Asia/Jakarta');
            $table->boolean('tax_enabled')->default(false);
            $table->integer('tax_rate_bp')->default(0);
            $table->smallInteger('service_level')->default(90);
            $table->integer('review_period_days')->default(7);
            $table->integer('max_manual_discount_bp')->default(10000);
            $table->integer('min_margin_bp')->default(1000);
            $table->bigInteger('default_opening_float')->default(0);
            $table->string('owner_whatsapp', 20)->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE shop_settings
            ADD CONSTRAINT shop_settings_single_row CHECK (id = 1),
            ADD CONSTRAINT shop_settings_tax_rate_bp CHECK (tax_rate_bp BETWEEN 0 AND 10000),
            ADD CONSTRAINT shop_settings_service_level CHECK (service_level IN (90, 95)),
            ADD CONSTRAINT shop_settings_review_period_days CHECK (review_period_days >= 1),
            ADD CONSTRAINT shop_settings_max_manual_discount_bp CHECK (max_manual_discount_bp BETWEEN 0 AND 10000),
            ADD CONSTRAINT shop_settings_min_margin_bp CHECK (min_margin_bp BETWEEN 0 AND 10000),
            ADD CONSTRAINT shop_settings_default_opening_float CHECK (default_opening_float >= 0)');

        DB::table('shop_settings')->insert(['id' => 1, 'business_name' => config('app.name'), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_settings');
    }
};
