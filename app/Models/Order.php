<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'courier_id',
        'courier_assigned_at',
        'total_price',
        'status',
        'payment_method',
        'payment_provider',
        'shipping_courier',
        'shipping_cost',
        'shipping_discount',
        'promo_discount',
        'promo_percent',
        'promo_label',
        'service_fee',
        'delivery_proof',
        'delivery_note',
        'received_at',
    ];

    protected $casts = [
        'courier_assigned_at' => 'datetime',
        'shipping_cost'       => 'integer',
        'shipping_discount'   => 'integer',
        'promo_discount'      => 'integer',
        'promo_percent'       => 'float',
        'service_fee'         => 'integer',
        'total_price'         => 'integer',
        'received_at'         => 'datetime',
    ];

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

    // Relasi: Kurir yang ditugaskan mengantar pesanan
    public function courier()
    {
        return $this->belongsTo(User::class, 'courier_id');
    }

    public function dispute()
    {
        return $this->hasOne(\App\Models\Dispute::class, 'order_id');
    }
}