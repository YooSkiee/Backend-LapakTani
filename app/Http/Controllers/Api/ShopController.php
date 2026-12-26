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
        $user = auth()->user();

        if ($user->role === 'admin') {
            return response()->json([
                'success' => true,
                'data'    => null
            ]);
        }

        $shop = Shop::with('user')->where('user_id', $user->id)->first();

        return response()->json([
            'success' => true,
            'data'    => $shop
        ]);
    }

    public function updateMyShop(Request $request)
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Admin tidak dapat mengelola toko.'
            ], 403);
        }

        $shop = Shop::where('user_id', $user->id)->first();

        if (!$shop || $shop->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Toko belum aktif atau belum disetujui Admin.'
            ], 403);
        }

        $request->validate([
            'shop_name'     => 'nullable|string|max:100|unique:shops,shop_name,' . $shop->id,
            'description'   => 'nullable|string|max:500',
            'address'       => 'nullable|string',
            'phone'         => 'nullable|string|max:20',
            'logo'          => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'farm_images'   => 'nullable|array|max:4',
            'farm_images.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $retained = [];
        if ($request->filled('retained_farm_images')) {
            $decoded = json_decode($request->retained_farm_images, true);
            if (is_array($decoded)) {
                $retained = array_values(array_filter($decoded));
            }
        } else {
            if (!empty($shop->farm_images) && is_array($shop->farm_images)) {
                $retained = $shop->farm_images;
            } elseif ($shop->farm_image) {
                $retained = [$shop->farm_image];
            }
        }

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
                Storage::disk('s3')->delete($oldPath);
            }
        }

        $allFarmImages = $retained;
        if ($request->hasFile('farm_images')) {
            foreach ($request->file('farm_images') as $file) {
                if (count($allFarmImages) >= 4) break;
                $allFarmImages[] = $file->store('shops/farms', 's3');
            }
        }

        $primaryFarmImage = $allFarmImages[0] ?? null;

        $logoPath = $shop->logo;
        if ($request->hasFile('logo')) {
            if ($logoPath) {
                Storage::disk('s3')->delete($logoPath);
            }
            $logoPath = $request->file('logo')->store('shops/logos', 's3');
        } elseif (!$logoPath && $user->avatar) {
            $logoPath = $user->avatar;
        }

        $payload = [
            'shop_name'   => $request->shop_name ?: ($shop->shop_name ?? $user->name),
            'description' => $request->description,
            'address'     => $request->address ?: ($shop->address ?? $user->address ?? '-'),
            'phone'       => $request->phone ?: ($shop->phone ?? $user->phone ?? '-'),
            'logo'        => $logoPath,
            'farm_image'  => $primaryFarmImage,
        ];

        if (Schema::hasColumn('shops', 'farm_images')) {
            $payload['farm_images'] = json_encode($allFarmImages);
        }

        $shop->update($payload);

        // Sinkronkan juga ke tabel users agar konsisten di seluruh halaman
        $user->update([
            'phone'   => $payload['phone'],
            'address' => $payload['address'],
            'avatar'  => $logoPath ?: $user->avatar,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Deskripsi toko dan foto kebun berhasil disimpan!',
            'data'    => $shop->fresh('user')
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

        if ($user->role === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Admin tidak dapat mendaftarkan toko.'
            ], 403);
        }

        $existingShop = Shop::where('user_id', $user->id)->first();

        // Cek apakah record toko yang ada merupakan draft kosong bawaan sistem lama
        $isIncompleteDraft = $existingShop && (
            empty($existingShop->phone) ||
            $existingShop->phone === '-' ||
            empty($existingShop->address) ||
            $existingShop->address === '-' ||
            empty($existingShop->farm_image)
        );

        if ($existingShop && !$isIncompleteDraft && in_array($existingShop->status, ['pending', 'approved'])) {
            return response()->json([
                'success' => false,
                'message' => $existingShop->status === 'approved'
                    ? 'Akun Anda sudah memiliki toko aktif.'
                    : 'Pendaftaran toko Anda sedang dalam peninjauan Admin.'
            ], 422);
        }

        $hasExistingFarm = $existingShop && !empty($existingShop->farm_image);

        $request->validate([
            'shop_name'   => 'required|string|max:100|unique:shops,shop_name,' . ($existingShop->id ?? 'NULL'),
            'description' => 'nullable|string|max:500',
            'address'     => 'required|string',
            'phone'       => 'required|string|max:20',
            'logo'        => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'farm_image'  => ($hasExistingFarm ? 'nullable' : 'required') . '|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $logoPath = $existingShop?->logo;
        if ($request->hasFile('logo')) {
            if ($logoPath) Storage::disk('s3')->delete($logoPath);
            $logoPath = $request->file('logo')->store('shops/logos', 's3');
        }

        $farmPath = $existingShop?->farm_image;
        if ($request->hasFile('farm_image')) {
            if ($farmPath) Storage::disk('s3')->delete($farmPath);
            $farmPath = $request->file('farm_image')->store('shops/farms', 's3');
        }

        if ($existingShop) {
            $existingShop->update([
                'shop_name'        => $request->shop_name,
                'description'      => $request->description,
                'address'          => $request->address,
                'phone'            => $request->phone,
                'logo'             => $logoPath,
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
                'farm_image'  => $farmPath,
                'status'      => 'pending',
            ]);
        }

        // Sinkronkan data No. HP, Alamat, dan Foto Toko ke tabel users agar langsung muncul di /profile
        $userUpdates = [
            'phone'   => $request->phone,
            'address' => $request->address,
        ];
        if ($logoPath) {
            $userUpdates['avatar'] = $logoPath;
        }
        $user->update($userUpdates);

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran toko berhasil dikirim! Menunggu verifikasi Admin.',
            'data'    => $shop->fresh('user')
        ], 201);
    }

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
                Storage::disk('s3')->delete($qrisPath);
            }
            $qrisPath = $request->file('qris_image')->store('shops/qris', 's3');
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