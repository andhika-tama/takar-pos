<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CLOSE-1..CLOSE-5, RPT-3, plan D23: one closing per shop per business date. The count is cash evidence.
        Schema::create('day_closings', function (Blueprint $table) {
            $table->id();
            $table->date('business_date'); // in the shop time zone
            $table->bigInteger('opening_float');
            $table->bigInteger('counted_cash');
            $table->bigInteger('expected_cash'); // at close; may be negative when refunds of older sales exceed the day's cash
            $table->bigInteger('cash_variance')->storedAs('counted_cash - expected_cash');
            $table->bigInteger('qris_pos_total'); // at close: QRIS sales of the date, voids and returns not netted (refunds are drawer cash)
            $table->bigInteger('qris_merchant_total')->nullable();
            $table->bigInteger('qris_difference')->nullable()->storedAs('qris_merchant_total - qris_pos_total');
            $table->foreignId('qris_recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('qris_recorded_at')->nullable();
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at');
            $table->text('note')->nullable();
            $table->timestampTz('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reopen_reason')->nullable();
        });

        DB::statement('CREATE UNIQUE INDEX day_closings_open_date ON day_closings (business_date) WHERE reopened_at IS NULL');
        DB::statement('ALTER TABLE day_closings
            ADD CONSTRAINT day_closings_money CHECK (opening_float >= 0 AND counted_cash >= 0 AND qris_pos_total >= 0
                AND (qris_merchant_total IS NULL OR qris_merchant_total >= 0)),
            ADD CONSTRAINT day_closings_qris_recorded CHECK ((qris_merchant_total IS NULL) = (qris_recorded_at IS NULL)
                AND (qris_merchant_total IS NULL) = (qris_recorded_by IS NULL)),
            ADD CONSTRAINT day_closings_reopen CHECK ((reopened_at IS NULL) = (reopened_by IS NULL)
                AND (reopened_at IS NULL) = (reopen_reason IS NULL))');

        // Only the merchant QRIS total (while open) and the reopen fields (once) may change; a reopened row is frozen.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION takar_day_closing_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'UPDATE' THEN
                    RAISE EXCEPTION 'day_closings: a submitted count cannot change (% refused)', TG_OP USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.reopened_at IS NOT NULL
                    OR (NEW.business_date, NEW.opening_float, NEW.counted_cash, NEW.expected_cash, NEW.qris_pos_total,
                        NEW.counted_by, NEW.closed_at, NEW.note)
                    IS DISTINCT FROM (OLD.business_date, OLD.opening_float, OLD.counted_cash, OLD.expected_cash,
                        OLD.qris_pos_total, OLD.counted_by, OLD.closed_at, OLD.note)
                THEN
                    RAISE EXCEPTION 'day_closings: a submitted count cannot change (% refused)', TG_OP USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER day_closings_guard BEFORE UPDATE OR DELETE ON day_closings
                FOR EACH ROW EXECUTE FUNCTION takar_day_closing_guard();
            CREATE TRIGGER day_closings_no_truncate BEFORE TRUNCATE ON day_closings
                FOR EACH STATEMENT EXECUTE FUNCTION takar_day_closing_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('day_closings');
        DB::unprepared('DROP FUNCTION IF EXISTS takar_day_closing_guard()');
    }
};
