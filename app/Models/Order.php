<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    // 👇 Tambahkan baris ini untuk mengizinkan Laravel mengisi tabel
    protected $fillable = ['user_id', 'total_price', 'status', 'payment_method', 'payment_provider'];

    // Relasi: Satu pesanan punya banyak item
    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    // Relasi: Pesanan ini milik siapa (pembeli)
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}