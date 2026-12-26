<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'courier_id')) {
                $table->foreignId('courier_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('orders', 'courier_assigned_at')) {
                $table->timestamp('courier_assigned_at')
                    ->nullable()
                    ->after('courier_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'courier_id')) {
                $table->dropConstrainedForeignId('courier_id');
            }
            if (Schema::hasColumn('orders', 'courier_assigned_at')) {
                $table->dropColumn('courier_assigned_at');
            }
        });
    }
};