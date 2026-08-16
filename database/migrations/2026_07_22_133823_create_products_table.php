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
    Schema::create('products', function (Blueprint $table) {
        $table->id();
        // Foreign keys
        $table->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
        $table->foreignId('category_id')->constrained()->cascadeOnDelete();
        
        // Data produk
        $table->string('name');
        $table->string('slug')->unique();
        $table->text('description');
        $table->integer('price'); 
        $table->integer('stock')->default(0);
        $table->string('image')->nullable();
        $table->timestamps();
    });
}
    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
