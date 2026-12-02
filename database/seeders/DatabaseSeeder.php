<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Shop;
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
        // 1. Membuat Akun Admin KebunKita
        User::create([
            'name'     => 'Admin KebunKita',
            'email'    => 'admin@kebunkita.test',
            'password' => Hash::make('password123'),
            'role'     => 'admin',
            'phone'    => '081200000001',
            'address'  => 'Kantor Pusat KebunKita, Medan',
        ]);

        // 2. Membuat Akun Penjual / Pemilik Nursery
        $penjual = User::create([
            'name'     => 'Bapak Budi (Flora Nursery)',
            'email'    => 'budi@kebunkita.test',
            'password' => Hash::make('password123'),
            'role'     => 'petani',
            'phone'    => '081234567890',
            'address'  => 'Jl. Kebun Bunga No. 12, Berastagi',
        ]);

        // 3. Membuat Toko / Nursery Aktif untuk Penjual
        $shop = Shop::create([
            'user_id'         => $penjual->id,
            'shop_name'       => 'Flora Indah Nursery',
            'description'     => 'Menyediakan berbagai bibit bunga unggul, tanaman hias, dan bibit buah berkualitas.',
            'address'         => 'Jl. Kebun Bunga No. 12, Berastagi',
            'phone'           => '081234567890',
            'status'          => 'approved',
            'accept_cod'      => true,
            'accept_transfer' => true,
            'bank_name'       => 'BCA',
            'account_number'  => '1234567890',
            'account_holder'  => 'Budi Santoso',
        ]);

        // 4. Membuat Akun Pembeli Contoh
        User::create([
            'name'     => 'Siti Pembeli',
            'email'    => 'pembeli@kebunkita.test',
            'password' => Hash::make('password123'),
            'role'     => 'pembeli',
            'phone'    => '081298765432',
            'address'  => 'Jl. Melati No. 45, Medan',
        ]);

        // 5. Membuat Kategori Produk
        $kategoriBibit = Category::create([
            'name'        => 'Bibit Bunga',
            'slug'        => 'bibit-bunga',
            'description' => 'Aneka bibit bunga hias dan tanaman berbunga siap tanam',
        ]);

        $kategoriTanaman = Category::create([
            'name'        => 'Tanaman Hias',
            'slug'        => 'tanaman-hias',
            'description' => 'Tanaman hias daun dan bunga untuk dekorasi dalam maupun luar ruangan',
        ]);

        $kategoriBunga = Category::create([
            'name'        => 'Bunga',
            'slug'        => 'bunga',
            'description' => 'Aneka bunga potong segar, buket, dan tanaman berbunga',
        ]);

        $kategoriBibitBuah = Category::create([
            'name'        => 'Bibit Buah',
            'slug'        => 'bibit-buah',
            'description' => 'Aneka bibit tanaman buah unggul siap tanam dan cepat berbuah',
        ]);

        // 6. Membuat Produk Contoh Sesuai Tema KebunKita & Satuan Baru
        Product::create([
            'farmer_id'   => $penjual->id,
            'shop_id'     => $shop->id,
            'category_id' => $kategoriBibit->id,
            'name'        => 'Bibit Mawar Merah Holland',
            'slug'        => Str::slug('Bibit Mawar Merah Holland') . '-' . Str::random(5),
            'description' => 'Bibit bunga mawar merah sehat dengan akar kuat, siap berbunga lebat.',
            'price'       => 25000,
            'stock'       => 40,
            'unit'        => 'pot',
        ]);

        Product::create([
            'farmer_id'   => $penjual->id,
            'shop_id'     => $shop->id,
            'category_id' => $kategoriTanaman->id,
            'name'        => 'Monstera Deliciosa Remaja',
            'slug'        => Str::slug('Monstera Deliciosa Remaja') . '-' . Str::random(5),
            'description' => 'Tanaman hias indoor populer dengan daun berlubang alami, sudah termasuk pot plastik.',
            'price'       => 65000,
            'stock'       => 15,
            'unit'        => 'pot',
        ]);

        Product::create([
            'farmer_id'   => $penjual->id,
            'shop_id'     => $shop->id,
            'category_id' => $kategoriBunga->id,
            'name'        => 'Bunga Krisan Kuning Segar',
            'slug'        => Str::slug('Bunga Krisan Kuning Segar') . '-' . Str::random(5),
            'description' => 'Bunga krisan kuning segar petik langsung dari kebun untuk dekorasi atau buket.',
            'price'       => 8000,
            'stock'       => 100,
            'unit'        => 'tangkai',
        ]);

        Product::create([
            'farmer_id'   => $penjual->id,
            'shop_id'     => $shop->id,
            'category_id' => $kategoriBibitBuah->id,
            'name'        => 'Bibit Jeruk Santang Madu Okulasi',
            'slug'        => Str::slug('Bibit Jeruk Santang Madu Okulasi') . '-' . Str::random(5),
            'description' => 'Bibit jeruk santang madu hasil okulasi, tinggi 50-70 cm, cocok ditanam di pot (tabulampot) maupun lahan.',
            'price'       => 45000,
            'stock'       => 25,
            'unit'        => 'polybag',
        ]);
    }
}