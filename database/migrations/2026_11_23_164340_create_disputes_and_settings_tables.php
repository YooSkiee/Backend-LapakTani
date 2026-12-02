<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Tabel Pengaturan Platform (Persentase Komisi LapakTani)
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('value');
            $table->timestamps();
        });

        // Isi default komisi platform = 5%
        DB::table('settings')->insert([
            'key' => 'commission_rate',
            'value' => '5',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Tabel Sengketa Transaksi (Disputes)
        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->onDelete('cascade');
            $table->foreignId('buyer_id')->constrained('users')->onDelete('cascade');
            $table->string('reason'); // Judul masalah: Barang rusak/busuk, Kurang timbangan, dll
            $table->text('description'); // Kronologi detail dari pembeli
            $table->string('evidence_image')->nullable(); // Foto bukti barang bermasalah
            $table->enum('status', ['open', 'resolved_refund', 'resolved_seller'])->default('open');
            $table->text('admin_note')->nullable(); // Keputusan & catatan resmi dari Admin
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disputes');
        Schema::dropIfExists('settings');
    }
};