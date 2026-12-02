<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_proof')->nullable()->after('status');
            $table->string('delivery_note')->nullable()->after('delivery_proof');
            $table->timestamp('received_at')->nullable()->after('delivery_note');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['delivery_proof', 'delivery_note', 'received_at']);
        });
    }
};