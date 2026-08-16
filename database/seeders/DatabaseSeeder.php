<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. Membuat Akun Petani
        $petani = User::create([
            'name' => 'Bapak Budi (Petani)',
            'email' => 'budi@lapaktani.test',
            'password' => Hash::make('password123'),
            'role' => 'petani',
            'phone' => '081234567890',
            'address' => 'Desa Makmur, Blok A No. 1'
        ]);

        // 2. Membuat Kategori Produk
        $kategoriSayur = Category::create([
            'name' => 'Sayuran Segar',
            'slug' => 'sayuran-segar',
            'description' => 'Berbagai macam sayuran organik dan non-organik'
        ]);

        $kategoriBuah = Category::create([
            'name' => 'Buah-buahan',
            'slug' => 'buah-buahan',
            'description' => 'Buah-buahan segar langsung petik dari kebun'
        ]);

        // 3. Membuat Produk Contoh dari Petani tersebut
        Product::create([
            'farmer_id' => $petani->id,
            'category_id' => $kategoriSayur->id,
            'name' => 'Kangkung Organik Cabut',
            'slug' => Str::slug('Kangkung Organik Cabut') . '-' . Str::random(5),
            'description' => 'Kangkung segar tanpa pestisida, dipanen pagi hari.',
            'price' => 5000,
            'stock' => 50,
        ]);

        Product::create([
            'farmer_id' => $petani->id,
            'category_id' => $kategoriBuah->id,
            'name' => 'Pisang Kepok Kuning',
            'slug' => Str::slug('Pisang Kepok Kuning') . '-' . Str::random(5),
            'description' => 'Pisang kepok manis cocok untuk digoreng atau direbus.',
            'price' => 15000,
            'stock' => 20,
        ]);
    }
}