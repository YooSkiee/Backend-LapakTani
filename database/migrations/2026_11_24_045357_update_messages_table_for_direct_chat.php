<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // Jadikan order_id opsional (nullable) agar bisa chat sebelum maupun sesudah checkout
            $table->unsignedBigInteger('order_id')->nullable()->change();

            // Tambahkan kolom receiver_id untuk menyimpan ID penerima pesan
            $table->foreignId('receiver_id')
                  ->nullable()
                  ->after('sender_id')
                  ->constrained('users')
                  ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropForeign(['receiver_id']);
            $table->dropColumn('receiver_id');
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
        });
    }
};