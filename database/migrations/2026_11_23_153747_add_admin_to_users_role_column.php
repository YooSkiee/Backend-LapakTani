<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('pembeli', 'petani', 'admin') NOT NULL DEFAULT 'pembeli'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('pembeli', 'petani') NOT NULL DEFAULT 'pembeli'");
    }
};