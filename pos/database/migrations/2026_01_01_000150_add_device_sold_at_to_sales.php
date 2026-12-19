<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // REV-1: the sale time the device claimed, for synced sales only (sold_at becomes received_at when the clock is flagged).
    // sales is insert-only; ADD COLUMN fires no row trigger.
    public function up(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->timestampTz('device_sold_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('device_sold_at'));
    }
};
