<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            // Menandai keranjang ini milik user (pembeli) yang mana
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            // Menandai produk apa yang dimasukkan
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            // Berapa jumlah yang mau dibeli
            $table->integer('quantity')->default(1);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('carts');
    }
};
