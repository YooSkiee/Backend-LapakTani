<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Cart extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'product_id', 'quantity'];

    // Relasi: Satu item di keranjang pasti milik satu Produk
    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}