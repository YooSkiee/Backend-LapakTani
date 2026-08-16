<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    // 👇 FUNGSI YANG HILANG: Untuk menampilkan semua sayur di Halaman Utama (Home) 👇
    public function index()
    {
        // Ambil semua produk beserta data kategori dan petaninya
        $products = Product::with(['category', 'farmer'])->orderBy('created_at', 'desc')->get();
        return response()->json(['success' => true, 'data' => $products]);
    }

    // 👇 FUNGSI YANG HILANG: Untuk melihat detail satu sayur 👇
    public function show($id)
    {
        $product = Product::with(['category', 'farmer'])->find($id);
        
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
        }
        
        return response()->json(['success' => true, 'data' => $product]);
    }

    // ====================================================================
    // FITUR MANAJEMEN ETALASE PETANI (Yang tadi sudah sukses kita buat)
    // ====================================================================

    // 1. Menampilkan daftar sayur milik Petani
    public function farmerProducts()
    {
        $products = Product::orderBy('created_at', 'desc')->get();
        return response()->json(['success' => true, 'data' => $products]);
    }

    // 2. Mesin untuk Menambah Produk Baru
    public function storeProduct(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric',
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('products', 'public');
        }

        $product = Product::create([
            'name' => $request->name,
            'slug' => Str::slug($request->name), // Otomatis bikin slug
            'price' => $request->price,
            'description' => $request->description,
            'image' => $imagePath,
            'farmer_id' => auth()->id(), 
            'category_id' => 1, // Kategori default
        ]);

        return response()->json([
            'success' => true, 
            'message' => 'Sayur berhasil ditambahkan!', 
            'data' => $product
        ]);
    }

    // 3. Mesin untuk Menghapus Produk
    public function deleteProduct($id)
    {
        $product = Product::find($id);
        
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Barang tidak ditemukan'], 404);
        }

        if ($product->image) {
            Storage::disk('public')->delete($product->image);
        }

        $product->delete();

        return response()->json(['success' => true, 'message' => 'Sayur berhasil dihapus dari etalase!']);
    }
}