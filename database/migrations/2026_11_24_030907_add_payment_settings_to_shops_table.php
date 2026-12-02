<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('accept_cod')->default(true)->after('rejection_reason');
            $table->boolean('accept_transfer')->default(true)->after('accept_cod');
            $table->string('bank_name')->nullable()->after('accept_transfer');       // Misal: BRI, BCA, Mandiri, DANA, GoPay
            $table->string('account_number')->nullable()->after('bank_name');       // Nomor rekening / No HP E-Wallet
            $table->string('account_holder')->nullable()->after('account_number');  // Atas nama pemilik rekening
            $table->string('qris_image')->nullable()->after('account_holder');      // Opsional: Foto kode QRIS toko
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn([
                'accept_cod',
                'accept_transfer',
                'bank_name',
                'account_number',
                'account_holder',
                'qris_image',
            ]);
        });
    }
};