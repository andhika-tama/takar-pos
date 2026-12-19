<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // OFF-9: the Owner marks a rejected sale as handled. A side table, because rejected_syncs is insert-only evidence.
    public function up(): void
    {
        Schema::create('rejected_sync_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rejected_sync_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('resolved_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('resolved_at');
            $table->string('note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rejected_sync_resolutions');
    }
};
