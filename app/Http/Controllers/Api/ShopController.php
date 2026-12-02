<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Review;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ShopController extends Controller
{
    public function myShop()
    {
        $shop = Shop::where('user_id', auth()->id())->first();

        return response()->json([
            'success' => true,
            'data' => $shop
        ]);
    }

    public function updateMyShop(Request $request)
    {
        $user = auth()->user();
        $shop = Shop::where('user_id', $user->id)->first();

        if (!$shop && $user->role !== 'petani') {
            return response()->json([
                'success' => false,
                'message' => 'Toko tidak ditemukan.'
            ], 404);
        }

        $request->validate([
            'shop_name'     => 'nullable|string|max:100',
            'description'   => 'nullable|string|max:500',
            'address'       => 'nullable|string',
            'phone'         => 'nullable|string|max:20',
            'farm_images'   => 'nullable|array|max:4',
            'farm_images.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        // Ambil daftar foto lama yang masih dipertahankan dari frontend
        $retained = [];
        if ($request->filled('retained_farm_images')) {
            $decoded = json_decode($request->retained_farm_images, true);
            if (is_array($decoded)) {
                $retained = array_values(array_filter($decoded));
            }
        } elseif ($shop) {
            if (!empty($shop->farm_images) && is_array($shop->farm_images)) {
                $retained = $shop->farm_images;
            } elseif ($shop->farm_image) {
                $retained = [$shop->farm_image];
            }
        }

        // Hapus file lama di storage yang sudah dihapus user dari grid
        if ($shop) {
            $previousImages = [];
            if (!empty($shop->farm_images)) {
                $previousImages = is_array($shop->farm_images)
                    ? $shop->farm_images
                    : (json_decode($shop->farm_images, true) ?: []);
            } elseif ($shop->farm_image) {
                $previousImages = [$shop->farm_image];
            }

            foreach ($previousImages as $oldPath) {
                if (!in_array($oldPath, $retained, true)) {
                    Storage::disk('public')->delete($oldPath);
                }
            }
        }

        // Upload foto kebun baru (maksimal total 4 foto)
        $allFarmImages = $retained;
        if ($request->hasFile('farm_images')) {
            foreach ($request->file('farm_images') as $file) {
                if (count($allFarmImages) >= 4) break;
                $allFarmImages[] = $file->store('shops/farms', 'public');
            }
        }

        $primaryFarmImage = $allFarmImages[0] ?? null;

        $payload = [
            'shop_name'   => $request->shop_name ?: ($shop->shop_name ?? $user->name),
            'description' => $request->description,
            'address'     => $request->address ?: ($shop->address ?? $user->address ?? '-'),
            'phone'       => $request->phone ?: ($shop->phone ?? $user->phone ?? '-'),
            'farm_image'  => $primaryFarmImage,
        ];

        if (Schema::hasColumn('shops', 'farm_images')) {
            $payload['farm_images'] = json_encode($allFarmImages);
        }

        if ($shop) {
            $shop->update($payload);
        } else {
            $shop = Shop::create(array_merge($payload, [
                'user_id' => $user->id,
                'status'  => 'approved',
            ]));
        }

        return response()->json([
            'success' => true,
            'message' => 'Deskripsi toko dan foto kebun berhasil disimpan!',
            'data'    => $shop->fresh()
        ]);
    }

    public function showPublicShop($sellerId)
    {
        $seller = User::find($sellerId);

        if (!$seller) {
            return response()->json([
                'success' => false,
                'message' => 'Toko penjual tidak ditemukan.'
            ], 404);
        }

        $shop = Shop::where('user_id', $seller->id)->first();

        $products = Product::with('category')
            ->where('farmer_id', $seller->id)
            ->orderBy('created_at', 'desc')
            ->get();

        $productIds = $products->pluck('id');

        $totalReviews = Review::whereIn('product_id', $productIds)->count();
        $averageRating = $totalReviews > 0
            ? round((float) Review::whereIn('product_id', $productIds)->avg('rating'), 1)
            : 0;

        $farmImages = [];
        if ($shop && !empty($shop->farm_images)) {
            $farmImages = is_array($shop->farm_images)
                ? $shop->farm_images
                : (json_decode($shop->farm_images, true) ?: []);
        } elseif ($shop?->farm_image) {
            $farmImages = [$shop->farm_image];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'seller' => [
                    'id'         => $seller->id,
                    'name'       => $seller->name,
                    'avatar'     => $seller->avatar,
                    'address'    => $shop?->address ?? $seller->address,
                    'created_at' => $seller->created_at,
                ],
                'shop' => [
                    'id'              => $shop?->id,
                    'shop_name'       => $shop?->shop_name ?? $seller->name,
                    'description'     => $shop?->description ?? 'Menyediakan berbagai pilihan bunga dan tanaman hias segar langsung dari kebun.',
                    'city'            => $shop?->address ?? $seller->address ?? null,
                    'logo'            => $shop?->logo ?? $seller->avatar ?? null,
                    'farm_image'      => $shop?->farm_image ?? null,
                    'farm_images'     => $farmImages,
                    'accept_cod'      => $shop ? ($shop->accept_cod ?? true) : true,
                    'accept_transfer' => $shop ? ($shop->accept_transfer ?? true) : true,
                ],
                'stats' => [
                    'total_products' => $products->count(),
                    'total_reviews'  => $totalReviews,
                    'average_rating' => $averageRating,
                ],
                'products' => $products,
            ]
        ]);
    }

    public function registerShop(Request $request)
    {
        $user = auth()->user();
        $existingShop = Shop::where('user_id', $user->id)->first();

        if ($existingShop && in_array($existingShop->status, ['pending', 'approved'])) {
            return response()->json([
                'success' => false,
                'message' => $existingShop->status === 'approved'
                    ? 'Akun Anda sudah memiliki toko aktif.'
                    : 'Pendaftaran toko Anda sedang dalam peninjauan Admin.'
            ], 422);
        }

        $request->validate([
            'shop_name'   => 'required|string|max:100|unique:shops,shop_name,' . ($existingShop->id ?? 'NULL'),
            'description' => 'nullable|string|max:500',
            'address'     => 'required|string',
            'phone'       => 'required|string|max:20',
            'logo'        => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'ktp_image'   => ($existingShop?->ktp_image ? 'nullable' : 'required') . '|image|mimes:jpeg,png,jpg,webp|max:2048',
            'farm_image'  => ($existingShop?->farm_image ? 'nullable' : 'required') . '|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $logoPath = $existingShop?->logo;
        if ($request->hasFile('logo')) {
            if ($logoPath) Storage::disk('public')->delete($logoPath);
            $logoPath = $request->file('logo')->store('shops/logos', 'public');
        }

        $ktpPath = $existingShop?->ktp_image;
        if ($request->hasFile('ktp_image')) {
            if ($ktpPath) Storage::disk('public')->delete($ktpPath);
            $ktpPath = $request->file('ktp_image')->store('shops/ktp', 'public');
        }

        $farmPath = $existingShop?->farm_image;
        if ($request->hasFile('farm_image')) {
            if ($farmPath) Storage::disk('public')->delete($farmPath);
            $farmPath = $request->file('farm_image')->store('shops/farms', 'public');
        }

        if ($existingShop) {
            $existingShop->update([
                'shop_name'        => $request->shop_name,
                'description'      => $request->description,
                'address'          => $request->address,
                'phone'            => $request->phone,
                'logo'             => $logoPath,
                'ktp_image'        => $ktpPath,
                'farm_image'       => $farmPath,
                'status'           => 'pending',
                'rejection_reason' => null,
            ]);
            $shop = $existingShop;
        } else {
            $shop = Shop::create([
                'user_id'     => $user->id,
                'shop_name'   => $request->shop_name,
                'description' => $request->description,
                'address'     => $request->address,
                'phone'       => $request->phone,
                'logo'        => $logoPath,
                'ktp_image'   => $ktpPath,
                'farm_image'  => $farmPath,
                'status'      => 'pending',
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran toko berhasil dikirim! Menunggu verifikasi Admin.',
            'data'    => $shop
        ], 201);
    }

    // 3. Simpan Pengaturan Pembayaran Toko (Bank, E-Wallet, QRIS, COD)
    public function updatePaymentSettings(Request $request)
    {
        $shop = Shop::where('user_id', auth()->id())->first();

        if (!$shop) {
            return response()->json([
                'success' => false,
                'message' => 'Toko tidak ditemukan. Silakan buka toko terlebih dahulu.'
            ], 404);
        }

        $acceptCod = filter_var($request->accept_cod, FILTER_VALIDATE_BOOLEAN);
        $acceptTransfer = filter_var($request->accept_transfer, FILTER_VALIDATE_BOOLEAN);

        if (!$acceptCod && !$acceptTransfer) {
            return response()->json([
                'success' => false,
                'message' => 'Minimal pilih satu metode pembayaran (COD atau Transfer).'
            ], 422);
        }

        $request->validate([
            'bank_name'      => ($acceptTransfer ? 'required' : 'nullable') . '|string|max:100',
            'account_number' => ($acceptTransfer ? 'required' : 'nullable') . '|string|max:50',
            'account_holder' => ($acceptTransfer ? 'required' : 'nullable') . '|string|max:100',
            'qris_image'     => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $qrisPath = $shop->qris_image;
        if ($request->hasFile('qris_image')) {
            if ($qrisPath) {
                Storage::disk('public')->delete($qrisPath);
            }
            $qrisPath = $request->file('qris_image')->store('shops/qris', 'public');
        }

        $shop->update([
            'accept_cod'      => $acceptCod,
            'accept_transfer' => $acceptTransfer,
            'bank_name'       => $request->bank_name,
            'account_number'  => $request->account_number,
            'account_holder'  => $request->account_holder,
            'qris_image'      => $qrisPath,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan pembayaran toko berhasil disimpan!',
            'data'    => $shop->fresh()
        ]);
    }
}