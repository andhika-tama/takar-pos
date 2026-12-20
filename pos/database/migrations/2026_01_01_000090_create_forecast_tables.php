<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Plan D14: one row per RefreshForecasts run; the restock page reads the latest succeeded one.
        Schema::create('forecast_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 10); // running, succeeded, failed
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->text('error')->nullable();
        });

        // The service's answer per product, in base units, with what it was computed from (plan D20).
        // Forecast figures are demand estimates, not money, so they are doubles.
        Schema::create('forecast_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('forecast_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete(); // derived data: never blocks deleting a product (CAT-4)
            $table->string('status', 20); // ok, insufficient_data, missing_lead_time
            $table->string('demand_class', 20)->nullable();
            $table->string('method', 10)->nullable(); // MA4, SES, Croston, SBA, TSB, AVG, CATEGORY
            $table->jsonb('forecast'); // weeks 1..4, or [] when nothing can be forecast
            $table->jsonb('baseline'); // the 4-week moving average, repeated per week, or []
            $table->double('weekly_rate')->nullable();
            $table->double('demand_deviation')->nullable();
            $table->double('safety_stock')->nullable();
            $table->double('reorder_point')->nullable();
            $table->double('target_level')->nullable();
            $table->integer('suggested_quantity')->nullable(); // base units; Task 34 reads it
            $table->integer('on_hand_snapshot');
            $table->integer('on_order_snapshot');
            $table->integer('lead_time_snapshot')->nullable();
            $table->integer('pack_size_snapshot'); // the purchase unit's factor
            $table->string('purchase_unit_name', 20);
            $table->string('base_unit_name', 20);
            $table->unique(['forecast_run_id', 'product_id']);
        });

        DB::statement("ALTER TABLE forecast_runs ADD CONSTRAINT forecast_runs_status CHECK (status IN ('running', 'succeeded', 'failed'))");
        DB::statement("ALTER TABLE forecast_results
            ADD CONSTRAINT forecast_results_status CHECK (status IN ('ok', 'insufficient_data', 'missing_lead_time')),
            ADD CONSTRAINT forecast_results_quantities CHECK (suggested_quantity >= 0 AND on_hand_snapshot >= 0
                AND on_order_snapshot >= 0 AND pack_size_snapshot >= 1)");
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_results');
        Schema::dropIfExists('forecast_runs');
    }
};
