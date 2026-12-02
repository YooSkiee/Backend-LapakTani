<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\Shop;
use App\Models\ShopWarning;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class ReviewController extends Controller
{
    // 1. Ambil daftar ulasan & rata-rata bintang untuk sebuah produk
    public function productReviews($productId)
    {
        $reviews = Review::with('user:id,name,avatar')
            ->where('product_id', $productId)
            ->orderBy('created_at', 'desc')
            ->get();

        $avgRating = $reviews->count() > 0 ? round($reviews->avg('rating'), 1) : 0;

        return response()->json([
            'success' => true,
            'average_rating' => $avgRating,
            'total_reviews' => $reviews->count(),
            'data' => $reviews,
        ]);
    }

    // 2. Ambil daftar kombinasi "order_id-product_id" yang sudah pernah diulas oleh user login
    public function myReviewedKeys()
    {
        $keys = Review::where('user_id', auth()->id())
            ->get(['order_id', 'product_id'])
            ->map(fn($r) => "{$r->order_id}-{$r->product_id}");

        return response()->json([
            'success' => true,
            'data' => $keys,
        ]);
    }

    // 3. Simpan ulasan baru dari pesanan yang sudah SELESAI + Evaluasi SP1 / SP2 / Pemblokiran Otomatis
    public function store(Request $request)
    {
        $request->validate([
            'order_id'   => 'required|exists:orders,id',
            'product_id' => 'required|exists:products,id',
            'rating'     => 'required|integer|min:1|max:5',
            'comment'    => 'nullable|string|max:1000',
            'image'      => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'images'     => 'nullable|array|max:4',
            'images.*'   => 'image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $userId = auth()->id();

        $order = Order::with('items')
            ->where('id', $request->order_id)
            ->where('user_id', $userId)
            ->first();

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        if ($order->status !== 'selesai') {
            return response()->json([
                'success' => false,
                'message' => 'Ulasan hanya dapat diberikan setelah pesanan berstatus SELESAI.'
            ], 422);
        }

        $hasProduct = $order->items->contains('product_id', (int) $request->product_id);
        if (!$hasProduct) {
            return response()->json([
                'success' => false,
                'message' => 'Produk tidak termasuk dalam pesanan ini.'
            ], 422);
        }

        $alreadyReviewed = Review::where('user_id', $userId)
            ->where('order_id', $request->order_id)
            ->where('product_id', $request->product_id)
            ->exists();

        if ($alreadyReviewed) {
            return response()->json([
                'success' => false,
                'message' => 'Kamu sudah memberikan ulasan untuk produk pada pesanan ini.'
            ], 422);
        }

        $storedPaths = [];
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $storedPaths[] = $file->store('reviews', 'public');
            }
        } elseif ($request->hasFile('image')) {
            $storedPaths[] = $request->file('image')->store('reviews', 'public');
        }

        $payload = [
            'user_id'    => $userId,
            'product_id' => $request->product_id,
            'order_id'   => $request->order_id,
            'rating'     => $request->rating,
            'comment'    => $request->comment,
            'image'      => $storedPaths[0] ?? null,
        ];

        if (Schema::hasColumn('reviews', 'images')) {
            $payload['images'] = json_encode($storedPaths);
        }

        $review = Review::create($payload);

        // Evaluasi otomatis ambang transaksi & rating produk (10 = SP1, 15 = SP2, 20 = Blokir)
        $this->evaluateProductRatingSanction((int) $request->product_id);

        return response()->json([
            'success' => true,
            'message' => 'Terima kasih! Ulasan kamu berhasil diterbitkan.',
            'data'    => $review->load('user:id,name,avatar'),
        ], 201);
    }

    /**
     * Evaluasi otomatis performa rating produk berdasarkan jumlah transaksi selesai:
     * - 10 transaksi selesai & rata-rata rating <= 3.0 -> Surat Peringatan 1 (SP1)
     * - 15 transaksi selesai & rata-rata rating <= 3.0 -> Surat Peringatan 2 (SP2)
     * - 20 transaksi selesai & rata-rata rating <= 3.0 -> Surat Pemblokiran Toko Otomatis
     */
    private function evaluateProductRatingSanction(int $productId): void
    {
        if (!Schema::hasTable('shop_warnings')) {
            return;
        }

        $product = Product::with('shop')->find($productId);
        if (!$product) {
            return;
        }

        $sellerId = $product->farmer_id ?? $product->user_id;
        $shop = $product->shop ?? Shop::where('user_id', $sellerId)->first();
        if (!$shop || !$sellerId) {
            return;
        }

        // Hitung jumlah transaksi selesai (order unik berstatus 'selesai') untuk produk ini
        $completedTransactions = OrderItem::where('product_id', $productId)
            ->whereHas('order', fn($q) => $q->where('status', 'selesai'))
            ->distinct('order_id')
            ->count('order_id');

        $productReviews = Review::where('product_id', $productId)->get();
        if ($productReviews->isEmpty()) {
            return;
        }

        $avgRating = round((float) $productReviews->avg('rating'), 2);

        // Hanya bertindak jika rata-rata rating rendah (<= 3.0 bintang)
        if ($avgRating > 3.0) {
            return;
        }

        $level = null;
        if ($completedTransactions >= 20) {
            $level = 'blocked';
        } elseif ($completedTransactions >= 15) {
            $level = 'sp2';
        } elseif ($completedTransactions >= 10) {
            $level = 'sp1';
        }

        if (!$level) {
            return;
        }

        // Cegah penerbitan ganda pada level yang sama yang belum diselesaikan/dipulihkan
        $alreadyIssued = ShopWarning::where('shop_id', $shop->id)
            ->where('product_id', $productId)
            ->where('level', $level)
            ->where('is_resolved', false)
            ->exists();

        if ($alreadyIssued) {
            return;
        }

        $adminUser = User::where('role', 'admin')->first();

        if ($level === 'sp1') {
            $title = "Surat Peringatan Pertama (SP1) — Evaluasi Kualitas Produk";
            $message = "Halo {$shop->shop_name}, sistem KebunKita mendeteksi produk \"{$product->name}\" telah mencapai {$completedTransactions} transaksi selesai dengan rata-rata rating {$avgRating} ★ (di bawah standar minimum 3.1 ★). Mohon segera perbaiki kualitas bibit/tanaman serta standar pengemasan. Balas pesan ini jika butuh pendampingan dari Tim Admin.";
        } elseif ($level === 'sp2') {
            $title = "Surat Peringatan Kedua (SP2) — Peringatan Keras Sebelum Pemblokiran";
            $message = "PERINGATAN KEDUA untuk {$shop->shop_name}: Produk \"{$product->name}\" telah mencapai {$completedTransactions} transaksi selesai dengan rata-rata rating tetap rendah ({$avgRating} ★) setelah SP1. Jika hingga 20 transaksi rating tidak membaik di atas 3.0 ★, toko akan diblokir otomatis oleh sistem. Segera hubungi Admin melalui chat ini untuk klarifikasi & rencana perbaikan.";
        } else {
            $title = "Surat Pemblokiran Toko Otomatis — Pelanggaran Standar Kualitas";
            $message = "PEMBERITAHUAN PEMBLOKIRAN: Toko \"{$shop->shop_name}\" resmi dibekukan sementara oleh sistem KebunKita karena produk \"{$product->name}\" telah mencapai {$completedTransactions} transaksi selesai dengan rata-rata rating {$avgRating} ★ setelah SP1 & SP2. Silakan ajukan banding & bukti perbaikan melalui chat ini agar Admin dapat meninjau pemulihan toko Anda.";

            // Ubah status toko menjadi suspended agar tidak tampil aktif di marketplace
            $shop->update([
                'status'           => 'suspended',
                'rejection_reason' => "Diblokir otomatis: Rating produk \"{$product->name}\" ({$avgRating} ★) pada {$completedTransactions} transaksi.",
            ]);
        }

        ShopWarning::create([
            'shop_id'           => $shop->id,
            'seller_id'         => $sellerId,
            'product_id'        => $productId,
            'level'             => $level,
            'transaction_count' => $completedTransactions,
            'average_rating'    => $avgRating,
            'title'             => $title,
            'message'           => $message,
            'is_resolved'       => false,
        ]);

        // 1. Kirim Notifikasi Lonceng ke Seller
        AppNotification::send(
            $sellerId,
            $title,
            $message,
            'shop',
            $adminUser ? "/chat/{$adminUser->id}" : '/analytics'
        );

        // 2. Kirim Surat Resmi langsung ke Room Chat Admin <-> Seller
        if ($adminUser && class_exists(Message::class)) {
            Message::create([
                'sender_id'   => $adminUser->id,
                'receiver_id' => $sellerId,
                'message'     => "📋 [{$title}]\n\n{$message}",
                'is_read'     => false,
            ]);
        }
    }
}