<?php

use App\Support\InsertOnly;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        InsertOnly::createFunction();
    }

    public function down(): void
    {
        InsertOnly::dropFunction();
    }
};
