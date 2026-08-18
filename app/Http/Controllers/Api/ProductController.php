<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    // 👇 FUNGSI UNTUK HALAMAN UTAMA (Semua orang bisa lihat) 👇
    public function index()
    {
        $products = Product::with(['category', 'farmer'])->orderBy('created_at', 'desc')->get();
        return response()->json(['success' => true, 'data' => $products]);
    }

    public function show($id)
    {
        $product = Product::with(['category', 'farmer'])->find($id);
        
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
        }
        
        return response()->json(['success' => true, 'data' => $product]);
    }

    // ====================================================================
    // FITUR MANAJEMEN ETALASE PETANI (Khusus yang Login)
    // ====================================================================

    // 1. Menampilkan daftar produk (DIPERBAIKI: Hanya milik petani yang login)
    public function farmerProducts()
    {
        // Tambahkan where() untuk memfilter berdasarkan ID petani yang sedang login
        $products = Product::with('category')
                    ->where('farmer_id', auth()->id())
                    ->orderBy('created_at', 'desc')
                    ->get();
                    
        return response()->json(['success' => true, 'data' => $products]);
    }

    // 2. Mesin untuk Menambah Produk Baru
    public function storeProduct(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric',
            'category_id' => 'required|numeric', 
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'unit' => 'required|string',
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('products', 'public');
        }

        $product = Product::create([
            'name' => $request->name,
            'slug' => Str::slug($request->name), 
            'price' => $request->price,
            'description' => $request->description,
            'image' => $imagePath,
            'farmer_id' => auth()->id(), 
            'category_id' => $request->category_id,
            'unit' => $request->unit,
        ]);

        return response()->json([
            'success' => true, 
            'message' => 'Produk berhasil ditambahkan!',
            'data' => $product
        ]);
    }

    // 👇 INI DIA MESIN BARU YANG TADI HILANG: Untuk Mengedit Produk 👇
    public function updateProduct(Request $request, $id)
    {
        // Cari produk berdasarkan ID dan pastikan itu milik petani yang sedang login
        $product = Product::where('id', $id)->where('farmer_id', auth()->id())->first();

        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan atau Anda tidak memiliki akses mengubahnya'], 404);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric',
            'category_id' => 'required|numeric',
            'unit' => 'required|string', // Pastikan satuan ikut divalidasi
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        // Siapkan data teks yang mau diupdate
        $dataUpdate = [
            'name' => $request->name,
            'slug' => Str::slug($request->name), 
            'price' => $request->price,
            'category_id' => $request->category_id,
            'unit' => $request->unit,
            'description' => $request->description,
        ];

        // Cek jika petani mengupload foto baru
        if ($request->hasFile('image')) {
            // Hapus foto lama dari brankas (jika sebelumnya punya foto)
            if ($product->image) {
                Storage::disk('public')->delete($product->image);
            }
            // Simpan foto baru
            $dataUpdate['image'] = $request->file('image')->store('products', 'public');
        }

        // Simpan perubahan ke database
        $product->update($dataUpdate);

        return response()->json([
            'success' => true, 
            'message' => 'Detail produk berhasil diperbarui!',
            'data' => $product
        ]);
    }

    // 4. Mesin untuk Menghapus Produk
    public function deleteProduct($id)
    {
        $product = Product::where('id', $id)->where('farmer_id', auth()->id())->first();
        
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan atau Anda tidak memiliki akses menghapusnya'], 404);
        }

        if ($product->image) {
            Storage::disk('public')->delete($product->image);
        }

        $product->delete();

        return response()->json(['success' => true, 'message' => 'Produk berhasil dihapus dari etalase!']);
    }
}