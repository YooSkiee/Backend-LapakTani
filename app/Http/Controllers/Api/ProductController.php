<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    // 👇 FUNGSI UNTUK HALAMAN UTAMA (Semua orang bisa lihat) 👇
    public function index()
    {
        $products = Product::with(['category', 'farmer.shop', 'shop'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json(['success' => true, 'data' => $products]);
    }

    public function show($id)
    {
        $product = Product::with(['category', 'farmer.shop', 'shop'])->find($id);

        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
        }

        // Fallback: jika produk lama shop_id-nya masih null, ambil shop dari pemilik produk
        if (!$product->shop && $product->farmer?->shop) {
            $product->setRelation('shop', $product->farmer->shop);
        }

        return response()->json(['success' => true, 'data' => $product]);
    }

    // ====================================================================
    // FITUR MANAJEMEN ETALASE PENJUAL (Khusus yang Login)
    // ====================================================================

    // 1. Menampilkan daftar produk milik penjual yang login
    public function farmerProducts()
    {
        $products = Product::with(['category', 'shop'])
            ->where('farmer_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json(['success' => true, 'data' => $products]);
    }

    // 2. Mesin untuk Menambah Produk Baru (Maksimal 4 Foto)
    public function storeProduct(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'category_id' => 'required|exists:categories,id',
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'images' => 'nullable|array|max:4',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
            'unit' => 'required|string|max:50',
            'stock' => 'nullable|integer|min:0',
        ]);

        $uploadedPaths = [];

        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $uploadedPaths[] = $file->store('products', 'public');
            }
        } elseif ($request->hasFile('image')) {
            $uploadedPaths[] = $request->file('image')->store('products', 'public');
        }

        // Ambil data toko milik penjual yang sedang login (jika sudah punya toko)
        $shop = Shop::where('user_id', auth()->id())->first();

        $product = Product::create([
            'name' => $request->name,
            'slug' => Str::slug($request->name) . '-' . Str::lower(Str::random(5)),
            'price' => $request->price,
            'description' => $request->description,
            'image' => $uploadedPaths[0] ?? null,
            'images' => !empty($uploadedPaths) ? $uploadedPaths : null,
            'farmer_id' => auth()->id(),
            'shop_id' => $shop?->id,
            'category_id' => $request->category_id,
            'unit' => $request->unit,
            'stock' => $request->stock ?? 10,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil ditambahkan!',
            'data' => $product->load('category')
        ]);
    }

    // 3. Mesin untuk Mengedit Produk (Mendukung Pertahankan Foto Lama + Tambah Foto Baru maks. 4)
    public function updateProduct(Request $request, $id)
    {
        $product = Product::where('id', $id)->where('farmer_id', auth()->id())->first();

        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan atau kamu tidak memiliki akses mengubahnya'], 404);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'category_id' => 'required|exists:categories,id',
            'unit' => 'required|string|max:50',
            'stock' => 'required|integer|min:0',
            'description' => 'nullable|string',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'images' => 'nullable|array|max:4',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
            'existing_images' => 'nullable',
            'existing_images.*' => 'string',
        ]);

        $shop = Shop::where('user_id', auth()->id())->first();

        $dataUpdate = [
            'name' => $request->name,
            'slug' => $product->name === $request->name
                ? $product->slug
                : Str::slug($request->name) . '-' . Str::lower(Str::random(5)),
            'price' => $request->price,
            'category_id' => $request->category_id,
            'unit' => $request->unit,
            'stock' => $request->stock,
            'description' => $request->description,
            'shop_id' => $product->shop_id ?? $shop?->id,
        ];

        $oldImages = is_array($product->images)
            ? $product->images
            : ($product->image ? [$product->image] : []);

        // Jika frontend mengirim existing_images / images[] (multi-foto)
        if ($request->has('existing_images') || $request->hasFile('images')) {
            $keptImages = $request->input('existing_images', []);
            if (!is_array($keptImages)) {
                $keptImages = [];
            }

            // Hapus file foto lama yang dibuang oleh penjual
            foreach ($oldImages as $oldPath) {
                if (!in_array($oldPath, $keptImages)) {
                    Storage::disk('public')->delete($oldPath);
                }
            }

            $finalImages = array_slice($keptImages, 0, 4);

            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $file) {
                    if (count($finalImages) < 4) {
                        $finalImages[] = $file->store('products', 'public');
                    }
                }
            }

            $dataUpdate['image'] = $finalImages[0] ?? null;
            $dataUpdate['images'] = !empty($finalImages) ? $finalImages : null;
        } elseif ($request->hasFile('image')) {
            // Fallback jika frontend lama mengirim single 'image'
            foreach ($oldImages as $oldPath) {
                Storage::disk('public')->delete($oldPath);
            }
            $newPath = $request->file('image')->store('products', 'public');
            $dataUpdate['image'] = $newPath;
            $dataUpdate['images'] = [$newPath];
        }

        $product->update($dataUpdate);

        return response()->json([
            'success' => true,
            'message' => 'Detail produk berhasil diperbarui!',
            'data' => $product->fresh()->load('category')
        ]);
    }

    // 4. Mesin untuk Menghapus Produk (Bersihkan semua file foto)
    public function deleteProduct($id)
    {
        $product = Product::where('id', $id)->where('farmer_id', auth()->id())->first();

        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan atau kamu tidak memiliki akses menghapusnya'], 404);
        }

        $allImages = is_array($product->images)
            ? $product->images
            : ($product->image ? [$product->image] : []);

        foreach (array_unique($allImages) as $path) {
            if ($path) {
                Storage::disk('public')->delete($path);
            }
        }

        $product->delete();

        return response()->json(['success' => true, 'message' => 'Produk berhasil dihapus dari etalase!']);
    }
}