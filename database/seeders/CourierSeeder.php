<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class CourierSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'kurir@kebunkita.com'],
            [
                'name'     => 'Budi Kurir KebunKita',
                'password' => Hash::make('kurir12345'),
                'role'     => 'kurir',
                'phone'    => '081234567890',
                'address'  => 'Medan, Sumatera Utara',
            ]
        );
    }
}