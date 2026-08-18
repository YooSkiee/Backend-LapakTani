<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    protected $fillable = [
        'farmer_id', 'category_id', 'name', 'slug', 
        'description', 'price', 'stock', 'image', 'unit'
    ];

    // Relasi (Inverse): Produk ini milik petani siapa?
    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    // Relasi (Inverse): Produk ini masuk kategori apa?
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
