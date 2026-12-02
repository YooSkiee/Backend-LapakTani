<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShopWarning extends Model
{
    use HasFactory;

    protected $fillable = [
        'shop_id',
        'seller_id',
        'product_id',
        'level',
        'transaction_count',
        'average_rating',
        'title',
        'message',
        'is_resolved',
        'resolved_at',
        'admin_note',
    ];

    protected $casts = [
        'is_resolved' => 'boolean',
        'resolved_at' => 'datetime',
    ];

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}