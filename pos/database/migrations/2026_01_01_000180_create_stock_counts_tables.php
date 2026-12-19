<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // OPN-1 to OPN-3, D24: a line keeps the on-hand it saw when its count last changed.
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete(); // null: the whole shop
            $table->string('status', 10)->default('open');
            $table->foreignId('started_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->integer('counted'); // base units
            $table->integer('recorded_on_hand'); // base units, when `counted` last changed
            $table->timestampTz('counted_at');
            $table->unique(['stock_count_id', 'product_id']);
        });

        DB::statement("ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_status CHECK (status IN ('open', 'finished', 'cancelled'))");
        // One open count at a time, even under a double submit.
        DB::statement("CREATE UNIQUE INDEX stock_counts_one_open ON stock_counts ((1)) WHERE status = 'open'");
        DB::statement('ALTER TABLE stock_count_lines ADD CONSTRAINT stock_count_lines_counted CHECK (counted >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};
