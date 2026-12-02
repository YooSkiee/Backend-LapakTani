<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    protected $fillable = [
        'farmer_id', 'category_id', 'name', 'slug',
        'description', 'price', 'stock', 'image', 'images', 'unit', 'shop_id', 'farm_image'
    ];

    protected $casts = [
        'images' => 'array',
    ];

    // Relasi (Inverse): produk ini milik penjual siapa?
    // Nama relasi dan kolom (farmer, farmer_id) sengaja tidak diubah
    // supaya API, frontend, dan data lama tetap jalan.
    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    // Relasi (Inverse): produk ini masuk kategori apa?
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    // Relasi (Inverse): produk ini dijual di toko mana?
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    // Relasi: ulasan pembeli untuk produk ini (terbaru di atas)
    public function reviews()
    {
        return $this->hasMany(Review::class)->orderBy('created_at', 'desc');
    }
}