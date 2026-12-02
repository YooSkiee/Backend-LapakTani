<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shop extends Model
{
    protected $fillable = [
        'user_id',
        'shop_name',
        'description',
        'address',
        'phone',
        'logo',
        'ktp_image',
        'farm_image',
        'status',
        'rejection_reason',
        'accept_cod',
        'accept_transfer',
        'bank_name',
        'account_number',
        'account_holder',
        'qris_image',
    ];

    protected $casts = [
        'accept_cod' => 'boolean',
        'accept_transfer' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }
}