<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The review page and the sale detail look gaps up by sale; Postgres does not index a foreign key on its own.
    public function up(): void
    {
        Schema::table('stock_gaps', fn (Blueprint $table) => $table->index('sale_id'));
    }

    public function down(): void
    {
        Schema::table('stock_gaps', fn (Blueprint $table) => $table->dropIndex(['sale_id']));
    }
};
