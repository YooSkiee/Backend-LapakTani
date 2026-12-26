<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Dispute;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Product;
use App\Models\Review;
use App\Models\Shop;
use App\Models\ShopWarning;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    private function checkAdmin()
    {
        if (auth()->user()?->role !== 'admin') {
            abort(403, 'Akses ditolak. Khusus Admin KebunKita.');
        }
    }

    private function courierApiBaseUrl(): string
    {
        return rtrim(
            (string) env(
                'COURIER_BACKEND_URL',
                env('COURIER_API_URL', 'https://bell-worldwide-referral-informational.trycloudflare.com/api')
            ),
            '/'
        );
    }

    private function courierWebhookSecret(): string
    {
        return (string) env('COURIER_WEBHOOK_SECRET', 'kebunkita-courier-secret-2026');
    }

    private function resolveCourierPhotoUrl(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        // Biarkan URL Supabase Storage apa adanya
        if (str_contains(strtolower($raw), '/storage/v1/object/')) {
            return $raw;
        }

        // Ambil host aktif tanpa /api di belakang
        $baseHost = preg_replace('#/api/?$#', '', $this->courierApiBaseUrl());

        // Jika URL lama mengandung /api/courier-photos/..., /courier-photos/..., atau /storage/...
        if (preg_match('#^https?://[^/]+(?:/api)?(/(?:storage|courier-photos)/.+)$#i', $raw, $m)) {
            $path = $m[1];
            if (str_starts_with($path, '/courier-photos/')) {
                return $baseHost . '/storage' . $path;
            }
            return $baseHost . $path;
        }

        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://')) {
            return $raw;
        }

        $cleanPath = ltrim($raw, '/');
        if (str_starts_with($cleanPath, 'storage/')) {
            return $baseHost . '/' . $cleanPath;
        }

        return $baseHost . '/storage/' . $cleanPath;
    }

    private function normalizeCourierRow(array $c): array
    {
        $rawPhoto = $c['photo_url']
            ?? $c['photo']
            ?? $c['avatar']
            ?? $c['profile_photo']
            ?? $c['image']
            ?? null;
        $resolvedPhoto = $this->resolveCourierPhotoUrl($rawPhoto);

        $c['photo_url'] = $resolvedPhoto;
        $c['photo'] = $resolvedPhoto;
        $c['avatar'] = $resolvedPhoto;

        $status = strtolower(trim((string) ($c['verification_status'] ?? '')));
        $c['verification_status'] = $status !== '' ? $status : 'pending';

        return $c;
    }

    private function fetchCouriersFromDatabase(): array
    {
        return User::where('role', 'courier')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($u) => $this->normalizeCourierRow($u->toArray()))
            ->all();
    }

    private function updateCourierVerificationInDb($id, string $status, ?string $reason = null): ?array
    {
        $exists = DB::table('users')
            ->where('id', $id)
            ->where('role', 'courier')
            ->exists();

        if (! $exists) {
            return null;
        }

        $update = ['updated_at' => now()];
        if (Schema::hasColumn('users', 'verification_status')) {
            $update['verification_status'] = $status;
        }
        if (Schema::hasColumn('users', 'rejection_reason')) {
            $update['rejection_reason'] = $status === 'rejected' ? $reason : null;
        }

        DB::table('users')
            ->where('id', $id)
            ->where('role', 'courier')
            ->update($update);

        $updated = User::find($id);

        return $updated ? $this->normalizeCourierRow($updated->toArray()) : null;
    }

    private function fetchCouriersFromService(): array
    {
        $endpoint = $this->courierApiBaseUrl() . '/admin/couriers';

        try {
            $res = Http::connectTimeout(5)
                ->timeout(10)
                ->acceptJson()
                ->withHeaders(['X-Webhook-Secret' => $this->courierWebhookSecret()])
                ->get($endpoint, [
                    'webhook_secret' => $this->courierWebhookSecret(),
                ]);

            if ($res->successful()) {
                $rawList = $res->json('data') ?? $res->json('couriers') ?? $res->json();
                if (is_array($rawList) && array_is_list($rawList) && count($rawList) > 0) {
                    return collect($rawList)
                        ->map(fn ($c) => is_array($c) ? $this->normalizeCourierRow($c) : $c)
                        ->all();
                }

                Log::warning('Response couriers dari service kosong, fallback ke DB', [
                    'url' => $endpoint,
                ]);
            } else {
                Log::warning('Gagal fetch couriers dari service, fallback ke DB', [
                    'url'    => $endpoint,
                    'status' => $res->status(),
                    'body'   => $res->body(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Exception fetchCouriersFromService, fallback ke DB: ' . $e->getMessage(), [
                'url' => $endpoint,
            ]);
        }

        return $this->fetchCouriersFromDatabase();
    }

    /**
     * Ambil identitas toko asli dari sebuah produk (melalui relasi shop langsung atau farmer->shop)
     */
    private function resolveProductShop($product, $shopsByUserId = null): array
    {
        if (!$product) {
            return [
                'shop_id'   => null,
                'shop_name' => 'Penjual Terdaftar',
            ];
        }

        $ownerId = $product->farmer_id ?? $product->user_id;
        $shop = $product->shop
            ?? $product->farmer?->shop
            ?? ($ownerId && $shopsByUserId ? $shopsByUserId->get($ownerId) : null)
            ?? ($ownerId ? Shop::where('user_id', $ownerId)->first() : null);

        $shopName = $shop?->shop_name
            ?? $product->farmer?->name
            ?? ($ownerId ? User::where('id', $ownerId)->value('name') : null)
            ?? 'Penjual Terdaftar';

        return [
            'shop_id'   => $shop?->id,
            'shop_name' => $shopName,
        ];
    }

    // 1. Dashboard Utama: Statistik, Toko, Mitra Kurir, Moderasi Produk, Laporan Keuangan, Sengketa & Pencairan
    public function dashboard()
    {
        $this->checkAdmin();

        $shops = Shop::with('user')
            ->orderByRaw("CASE status WHEN 'pending' THEN 1 WHEN 'suspended' THEN 2 WHEN 'approved' THEN 3 WHEN 'rejected' THEN 4 ELSE 5 END")
            ->orderBy('created_at', 'desc')
            ->get();

        $shopsByUserId = $shops->keyBy('user_id');

        $users = User::with('shop')
            ->orderBy('created_at', 'desc')
            ->get();

        // Gabungkan akun ber-role 'petani' yang belum memiliki record di tabel shops agar semua toko tampil utuh
        $virtualShops = $users
            ->filter(fn($u) => $u->role === 'petani' && !$shopsByUserId->has($u->id))
            ->map(function ($u) {
                return [
                    'id'               => "user-{$u->id}",
                    'user_id'          => $u->id,
                    'shop_name'        => $u->name ?: 'Toko Mitra KebunKita',
                    'description'      => null,
                    'address'          => $u->address ?: '-',
                    'phone'            => $u->phone ?: '-',
                    'logo'             => $u->avatar,
                    'farm_image'       => null,
                    'status'           => 'approved',
                    'rejection_reason' => null,
                    'created_at'       => $u->created_at,
                    'updated_at'       => $u->updated_at,
                    'is_virtual'       => true,
                    'user'             => [
                        'id'     => $u->id,
                        'name'   => $u->name,
                        'email'  => $u->email,
                        'phone'  => $u->phone,
                        'avatar' => $u->avatar,
                        'role'   => $u->role,
                    ],
                ];
            })
            ->values();

        $allShops = $shops->toBase()->concat($virtualShops)->values();

        // Ambil daftar mitra kurir dari KebunKita Kurir Backend (otomatis fallback ke tabel users jika tunnel offline)
        $couriers = collect($this->fetchCouriersFromService());

        $products = Product::with(['category', 'farmer.shop', 'shop'])
            ->orderBy('created_at', 'desc')
            ->get();

        $disputes = Dispute::with(['buyer', 'order.items.product.shop', 'order.items.product.farmer.shop'])
            ->orderByRaw("CASE status WHEN 'open' THEN 1 WHEN 'resolved_refund' THEN 2 WHEN 'resolved_seller' THEN 3 ELSE 4 END")
            ->orderBy('created_at', 'desc')
            ->get();

        $payouts = Payout::with(['user', 'shop'])
            ->orderByRaw("CASE status WHEN 'pending' THEN 1 WHEN 'approved' THEN 2 WHEN 'rejected' THEN 3 ELSE 4 END")
            ->orderBy('created_at', 'desc')
            ->get();

        // Daftar Surat Peringatan & Pemblokiran Otomatis
        $shopWarnings = Schema::hasTable('shop_warnings')
            ? ShopWarning::with(['shop', 'seller:id,name,email,phone', 'product:id,name,image'])
                ->orderBy('is_resolved', 'asc')
                ->orderBy('created_at', 'desc')
                ->get()
            : collect();

        // Monitoring Kesehatan Rating per Produk (untuk pantauan transaksi 10 / 15 / 20)
        $productHealth = $products->map(function ($prod) use ($shopsByUserId) {
            $completedTx = OrderItem::where('product_id', $prod->id)
                ->whereHas('order', fn($q) => $q->where('status', 'selesai'))
                ->distinct('order_id')
                ->count('order_id');

            $revQuery = Review::where('product_id', $prod->id);
            $revCount = $revQuery->count();
            $avgRating = $revCount > 0 ? round((float) $revQuery->avg('rating'), 2) : 0;

            $riskStatus = 'aman';
            if ($avgRating > 0 && $avgRating <= 3.0) {
                if ($completedTx >= 20) $riskStatus = 'blocked';
                elseif ($completedTx >= 15) $riskStatus = 'sp2';
                elseif ($completedTx >= 10) $riskStatus = 'sp1';
                else $riskStatus = 'pantau';
            }

            $resolvedShop = $this->resolveProductShop($prod, $shopsByUserId);
            $ownerId = $prod->farmer_id ?? $prod->user_id;
            $shopRecord = $prod->shop ?? ($ownerId ? $shopsByUserId->get($ownerId) : null);

            return [
                'product_id'             => $prod->id,
                'product_name'           => $prod->name,
                'product_image'          => $prod->image,
                'shop_id'                => $resolvedShop['shop_id'],
                'shop_name'              => $resolvedShop['shop_name'],
                'shop_status'            => $shopRecord?->status ?? 'approved',
                'seller_id'              => $ownerId,
                'seller_name'            => $prod->farmer?->name ?? '-',
                'completed_transactions' => $completedTx,
                'review_count'           => $revCount,
                'average_rating'         => $avgRating,
                'risk_status'            => $riskStatus,
            ];
        })->sortBy([
            fn($a, $b) => match ($a['risk_status']) { 'blocked' => 0, 'sp2' => 1, 'sp1' => 2, 'pantau' => 3, default => 4 }
                <=> match ($b['risk_status']) { 'blocked' => 0, 'sp2' => 1, 'sp1' => 2, 'pantau' => 3, default => 4 },
            fn($a, $b) => $b['completed_transactions'] <=> $a['completed_transactions'],
        ])->values();

        $commissionRate = (float) (DB::table('settings')->where('key', 'commission_rate')->value('value') ?? 5);

        $paidOrders = Order::with(['user', 'items.product.shop', 'items.product.farmer.shop', 'dispute'])
            ->where('status', '!=', 'pending')
            ->orderBy('created_at', 'desc')
            ->get();

        $grossGmv = 0;
        $refundedGmv = 0;
        $heldDisputeGmv = 0;

        $grossCommission = 0;
        $refundedCommission = 0;
        $heldDisputeCommission = 0;

        $financialLogs = [];

        $commissionOrders = $paidOrders->map(function ($order) use (
            $commissionRate,
            $shopsByUserId,
            &$grossGmv,
            &$refundedGmv,
            &$heldDisputeGmv,
            &$grossCommission,
            &$refundedCommission,
            &$heldDisputeCommission,
            &$financialLogs
        ) {
            $gross = (float) $order->total_price;
            $fee = ($gross * $commissionRate) / 100;
            $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);

            $resolvedShops = $order->items
                ->map(fn($item) => $this->resolveProductShop($item->product, $shopsByUserId))
                ->filter(fn($s) => !empty($s['shop_name']))
                ->unique('shop_name')
                ->values();

            $primaryShop = $resolvedShops->first() ?? ['shop_id' => null, 'shop_name' => 'Penjual Terdaftar'];
            $combinedShopNames = $resolvedShops->pluck('shop_name')->implode(', ') ?: $primaryShop['shop_name'];

            $dispute = $order->dispute;
            $disputeStatus = $dispute?->status ?? null;
            $isRefunded = $disputeStatus === 'resolved_refund';
            $isDisputeOpen = $disputeStatus === 'open';
            $isResolvedSeller = $disputeStatus === 'resolved_seller';

            $grossGmv += $gross;
            $grossCommission += $fee;

            $adjustmentNote = null;

            if ($isRefunded) {
                $refundedGmv += $gross;
                $refundedCommission += $fee;

                $adjustmentNote = "Dikurangi karena komplain pembeli disetujui (Refund). Alasan: {$dispute->reason}";

                $financialLogs[] = [
                    'id'           => $dispute->id,
                    'order_id'     => $order->id,
                    'invoice_code' => $invoiceCode,
                    'type'         => 'refund_deduction',
                    'title'        => "Pengurangan GMV & Komisi ({$invoiceCode})",
                    'buyer_name'   => $order->user?->name ?? 'Pembeli',
                    'shop_id'      => $primaryShop['shop_id'],
                    'shop_name'    => $combinedShopNames,
                    'gmv_deducted' => $gross,
                    'fee_deducted' => $fee,
                    'reason'       => $dispute->reason,
                    'admin_note'   => $dispute->admin_note,
                    'resolved_at'  => $dispute->updated_at,
                ];
            } elseif ($isDisputeOpen) {
                $heldDisputeGmv += $gross;
                $heldDisputeCommission += $fee;
                $adjustmentNote = "Dana & komisi ditahan sementara karena komplain pembeli sedang ditinjau Admin.";
            } elseif ($isResolvedSeller) {
                $adjustmentNote = "Komplain selesai (dana diteruskan ke penjual). Komisi tetap masuk ke platform.";
            }

            return [
                'id'               => $order->id,
                'invoice_code'     => $invoiceCode,
                'buyer_name'       => $order->user?->name ?? 'Pembeli',
                'shop_id'          => $primaryShop['shop_id'],
                'shop_name'        => $combinedShopNames,
                'status'           => $order->status,
                'dispute_status'   => $disputeStatus,
                'is_refunded'      => $isRefunded,
                'is_dispute_open'  => $isDisputeOpen,
                'adjustment_note'  => $adjustmentNote,
                'created_at'       => $order->created_at,
                'gross_amount'     => $gross,
                'effective_amount' => $isRefunded ? 0 : $gross,
                'admin_fee'        => $fee,
                'effective_fee'    => $isRefunded ? 0 : $fee,
                'seller_net'       => $isRefunded ? 0 : ($gross - $fee),
            ];
        });

        $netGmv = $grossGmv - $refundedGmv;
        $netCommission = $grossCommission - $refundedCommission;

        usort($financialLogs, fn($a, $b) => strtotime($b['resolved_at']) <=> strtotime($a['resolved_at']));

        return response()->json([
            'success' => true,
            'stats' => [
                'total_users'             => $users->count(),
                'active_shops'            => $allShops->where('status', 'approved')->count(),
                'pending_shops'           => $allShops->where('status', 'pending')->count(),
                'suspended_shops'         => $allShops->where('status', 'suspended')->count(),
                'pending_couriers'        => $couriers->where('verification_status', 'pending')->count(),
                'verified_couriers'       => $couriers->where('verification_status', 'approved')->count(),
                'active_warnings'         => $shopWarnings->where('is_resolved', false)->count(),
                'total_products'          => $products->count(),
                'total_orders'            => Order::count(),
                'gross_gmv'               => $grossGmv,
                'refunded_gmv'            => $refundedGmv,
                'held_dispute_gmv'        => $heldDisputeGmv,
                'total_gmv'               => $netGmv,
                'commission_rate'         => $commissionRate,
                'gross_commission'        => $grossCommission,
                'refunded_commission'     => $refundedCommission,
                'held_dispute_commission' => $heldDisputeCommission,
                'total_commission'        => $netCommission,
                'open_disputes'           => $disputes->where('status', 'open')->count(),
                'refund_count'            => $disputes->where('status', 'resolved_refund')->count(),
                'pending_payouts'         => $payouts->where('status', 'pending')->count(),
                'total_paid_out'          => (float) $payouts->where('status', 'approved')->sum('amount'),
            ],
            'shops'             => $allShops,
            'couriers'          => $couriers->values(),
            'users'             => $users,
            'products'          => $products,
            'disputes'          => $disputes,
            'payouts'           => $payouts,
            'commission_orders' => $commissionOrders,
            'financial_logs'    => $financialLogs,
            'shop_warnings'     => $shopWarnings,
            'product_health'    => $productHealth,
        ]);
    }

    // 1b. Daftar Mitra Kurir untuk Admin KebunKita
    public function couriers()
    {
        $this->checkAdmin();

        return response()->json([
            'success' => true,
            'data'    => $this->fetchCouriersFromService(),
        ]);
    }

    // 1c. Verifikasi / Setujui Mitra Kurir oleh Admin KebunKita
    public function approveCourier($id)
    {
        $this->checkAdmin();

        try {
            $res = Http::connectTimeout(5)
                ->timeout(10)
                ->acceptJson()
                ->withHeaders(['X-Webhook-Secret' => $this->courierWebhookSecret()])
                ->post($this->courierApiBaseUrl() . "/admin/couriers/{$id}/verify", [
                    'webhook_secret' => $this->courierWebhookSecret(),
                    'status'         => 'approved',
                ]);

            if ($res->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => $res->json('message') ?? 'Mitra kurir berhasil diverifikasi!',
                    'data'    => $res->json('data'),
                ]);
            }

            if (! $res->serverError() && $res->status() !== 404) {
                return response()->json([
                    'success' => false,
                    'message' => $res->json('message') ?? 'Gagal memverifikasi mitra kurir.',
                ], $res->status());
            }
        } catch (\Throwable $e) {
            Log::warning('Fallback DB approveCourier: ' . $e->getMessage());
        }

        $fallback = $this->updateCourierVerificationInDb($id, 'approved');
        if ($fallback) {
            return response()->json([
                'success' => true,
                'message' => 'Mitra kurir berhasil diverifikasi!',
                'data'    => $fallback,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Mitra kurir tidak ditemukan atau gagal terhubung ke server kurir.',
        ], 404);
    }

    // 1d. Tolak / Cabut Verifikasi Mitra Kurir oleh Admin KebunKita
    public function rejectCourier(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'rejection_reason' => 'required|string|max:255',
        ]);

        try {
            $res = Http::connectTimeout(5)
                ->timeout(10)
                ->acceptJson()
                ->withHeaders(['X-Webhook-Secret' => $this->courierWebhookSecret()])
                ->post($this->courierApiBaseUrl() . "/admin/couriers/{$id}/verify", [
                    'webhook_secret'   => $this->courierWebhookSecret(),
                    'status'           => 'rejected',
                    'rejection_reason' => $request->rejection_reason,
                ]);

            if ($res->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => $res->json('message') ?? 'Pengajuan mitra kurir ditolak.',
                    'data'    => $res->json('data'),
                ]);
            }

            if (! $res->serverError() && $res->status() !== 404) {
                return response()->json([
                    'success' => false,
                    'message' => $res->json('message') ?? 'Gagal menolak pengajuan kurir.',
                ], $res->status());
            }
        } catch (\Throwable $e) {
            Log::warning('Fallback DB rejectCourier: ' . $e->getMessage());
        }

        $fallback = $this->updateCourierVerificationInDb($id, 'rejected', $request->rejection_reason);
        if ($fallback) {
            return response()->json([
                'success' => true,
                'message' => 'Pengajuan mitra kurir ditolak.',
                'data'    => $fallback,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Mitra kurir tidak ditemukan atau gagal terhubung ke server kurir.',
        ], 404);
    }

    // 2. Verifikasi Seller: Setujui / Aktifkan Kembali Toko
    public function approveShop($id)
    {
        $this->checkAdmin();

        $shop = Shop::with('user')->findOrFail($id);

        $shop->update([
            'status'           => 'approved',
            'rejection_reason' => null,
        ]);

        if ($shop->user && $shop->user->role === 'pembeli') {
            $shop->user->update([
                'role' => 'petani',
            ]);
        }

        if ($shop->user_id) {
            AppNotification::send(
                $shop->user_id,
                'Status Toko Aktif!',
                "Toko \"{$shop->shop_name}\" kini dalam status aktif dan dapat berjualan kembali di KebunKita.",
                'shop',
                '/profile'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Toko "' . $shop->shop_name . '" berhasil diaktifkan!',
            'data'    => $shop,
        ]);
    }

    // 3. Verifikasi Seller: Tolak Toko
    public function rejectShop(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'rejection_reason' => 'required|string|max:500',
        ]);

        $shop = Shop::findOrFail($id);
        $shop->update([
            'status'           => 'rejected',
            'rejection_reason' => $request->rejection_reason,
        ]);

        if ($shop->user_id) {
            AppNotification::send(
                $shop->user_id,
                'Pendaftaran Toko Ditolak',
                "Pengajuan toko \"{$shop->shop_name}\" ditolak Admin. Alasan: {$request->rejection_reason}",
                'shop',
                '/profile'
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Pengajuan toko \"{$shop->shop_name}\" ditolak.",
            'data'    => $shop
        ]);
    }

    // 3b. Hapus Toko oleh Admin beserta Alasannya
    public function deleteShop(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'deletion_reason' => 'required|string|max:500',
        ]);

        try {
            $reason = trim($request->deletion_reason);
            $shop = null;
            $owner = null;
            $shopName = '';

            if (str_starts_with((string) $id, 'user-')) {
                $userId = (int) str_replace('user-', '', (string) $id);
                $owner = User::findOrFail($userId);
                $shop = Shop::where('user_id', $userId)->first();
                $shopName = $shop?->shop_name ?: $owner->name;
            } else {
                $shop = Shop::with('user')->findOrFail($id);
                $owner = $shop->user ?: ($shop->user_id ? User::find($shop->user_id) : null);
                $shopName = $shop->shop_name;
            }

            DB::transaction(function () use ($shop, $owner) {
                $hasShopId = Schema::hasColumn('products', 'shop_id');
                $hasFarmerId = Schema::hasColumn('products', 'farmer_id');
                $hasUserId = Schema::hasColumn('products', 'user_id');

                $productsQuery = Product::query();
                $productsQuery->where(function ($q) use ($shop, $owner, $hasShopId, $hasFarmerId, $hasUserId) {
                    if ($shop && $hasShopId) {
                        $q->orWhere('shop_id', $shop->id);
                    }
                    if ($owner && $hasFarmerId) {
                        $q->orWhere('farmer_id', $owner->id);
                    }
                    if ($owner && $hasUserId) {
                        $q->orWhere('user_id', $owner->id);
                    }
                });

                $sellerProducts = $productsQuery->get();
                foreach ($sellerProducts as $prod) {
                    if ($prod->image) {
                        try {
                            Storage::disk('s3')->delete($prod->image);
                        } catch (\Throwable $e) {
                        }
                    }
                    try {
                        $prod->delete();
                    } catch (\Throwable $e) {
                        if (Schema::hasColumn('products', 'stock')) {
                            $prod->update(['stock' => 0]);
                        }
                    }
                }

                if ($shop) {
                    if (Schema::hasTable('payouts') && Schema::hasColumn('payouts', 'shop_id')) {
                        DB::table('payouts')->where('shop_id', $shop->id)->update(['shop_id' => null]);
                    }
                    if (Schema::hasTable('shop_warnings') && Schema::hasColumn('shop_warnings', 'shop_id')) {
                        DB::table('shop_warnings')->where('shop_id', $shop->id)->delete();
                    }

                    if ($shop->logo) {
                        try {
                            Storage::disk('s3')->delete($shop->logo);
                        } catch (\Throwable $e) {
                        }
                    }
                    if ($shop->farm_image) {
                        try {
                            Storage::disk('s3')->delete($shop->farm_image);
                        } catch (\Throwable $e) {
                        }
                    }
                    $shop->delete();
                }

                if ($owner && $owner->role === 'petani') {
                    $owner->update(['role' => 'pembeli']);
                }
            });

            if ($owner) {
                $notifTitle = 'Toko Dihapus oleh Admin';
                $notifMessage = "Toko \"{$shopName}\" telah dihapus oleh Admin KebunKita. Alasan: {$reason}";

                try {
                    AppNotification::send(
                        $owner->id,
                        $notifTitle,
                        $notifMessage,
                        'shop',
                        '/open-shop'
                    );
                } catch (\Throwable $e) {
                }

                try {
                    if (class_exists(Message::class) && Schema::hasTable('messages')) {
                        $msgCol = Schema::hasColumn('messages', 'message') ? 'message' : 'content';
                        Message::create([
                            'sender_id'   => auth()->id(),
                            'receiver_id' => $owner->id,
                            $msgCol       => "⚠️ [PEMBERITAHUAN PENGHAPUSAN TOKO]\n\n{$notifMessage}",
                            'is_read'     => false,
                        ]);
                    }
                } catch (\Throwable $e) {
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Toko \"{$shopName}\" berhasil dihapus dan notifikasi alasan telah dikirim ke pemilik toko.",
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus toko: ' . $e->getMessage(),
            ], 500);
        }
    }

    // 4. Moderasi Konten: Hapus Produk yang Melanggar
    public function deleteProduct($id)
    {
        $this->checkAdmin();

        $product = Product::findOrFail($id);
        $ownerId = $product->farmer_id ?? $product->user_id;
        $productName = $product->name;

        if ($product->image) {
            Storage::disk('s3')->delete($product->image);
        }
        $product->delete();

        if ($ownerId) {
            AppNotification::send(
                $ownerId,
                'Produk Dihapus oleh Admin',
                "Produk \"{$productName}\" telah dihapus oleh Admin karena melanggar ketentuan KebunKita.",
                'product',
                '/'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Konten produk berhasil dihapus oleh Admin.'
        ]);
    }

    // 5. Pengelolaan Komisi: Ubah Persentase Komisi Platform
    public function updateCommission(Request $request)
    {
        $this->checkAdmin();

        $request->validate([
            'commission_rate' => 'required|numeric|min:0|max:50',
        ]);

        DB::table('settings')->updateOrInsert(
            ['key' => 'commission_rate'],
            [
                'value'      => (string) $request->commission_rate,
                'updated_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => "Tarif komisi platform berhasil diperbarui menjadi {$request->commission_rate}%!"
        ]);
    }

    // 6. Penyelesaian Sengketa Transaksi: Keputusan Admin
    public function resolveDispute(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'decision'   => 'required|in:resolved_refund,resolved_seller',
            'admin_note' => 'required|string|max:1000',
        ]);

        $dispute = Dispute::with(['order.items.product', 'buyer'])->findOrFail($id);
        $dispute->update([
            'status'     => $request->decision,
            'admin_note' => $request->admin_note,
        ]);

        if ($request->decision === 'resolved_seller' && $dispute->order) {
            $dispute->order->update(['status' => 'selesai']);
        }

        $invoiceCode = 'INV-KK-' . str_pad($dispute->order_id, 4, '0', STR_PAD_LEFT);
        $buyerName = $dispute->buyer?->name ?? 'Pembeli';

        $sellerIds = collect();
        if ($dispute->order && $dispute->order->items) {
            $sellerIds = $dispute->order->items
                ->map(fn($item) => $item->product?->farmer_id ?? $item->product?->user_id ?? null)
                ->filter()
                ->unique();
        }

        foreach ($sellerIds as $sellerId) {
            if ($request->decision === 'resolved_seller') {
                AppNotification::send(
                    $sellerId,
                    "Sengketa {$invoiceCode} Selesai • Dana Diteruskan",
                    "Komplain dari {$buyerName} pada pesanan {$invoiceCode} telah ditinjau Admin. Dana transaksi diteruskan ke akunmu dan siap ditarik. Catatan Admin: \"{$request->admin_note}\"",
                    'order',
                    '/incoming-orders'
                );
            } else {
                AppNotification::send(
                    $sellerId,
                    "Sengketa {$invoiceCode} Selesai • Dana Dikembalikan ke Pembeli",
                    "Admin menyetujui komplain dari {$buyerName} pada pesanan {$invoiceCode} dan mengembalikan dana ke pembeli. Catatan Admin: \"{$request->admin_note}\"",
                    'order',
                    '/incoming-orders'
                );
            }
        }

        if ($dispute->buyer_id) {
            if ($request->decision === 'resolved_seller') {
                AppNotification::send(
                    $dispute->buyer_id,
                    "Keputusan Komplain {$invoiceCode}",
                    "Komplainmu pada pesanan {$invoiceCode} telah ditinjau Admin dan dana diteruskan ke penjual. Catatan Admin: \"{$request->admin_note}\"",
                    'order',
                    '/my-orders'
                );
            } else {
                AppNotification::send(
                    $dispute->buyer_id,
                    "Komplain {$invoiceCode} Disetujui • Refund Diproses",
                    "Komplainmu pada pesanan {$invoiceCode} disetujui Admin dan pengembalian dana diproses. Catatan Admin: \"{$request->admin_note}\"",
                    'order',
                    '/my-orders'
                );
            }
        }

        $label = $request->decision === 'resolved_refund'
            ? 'Dana dikembalikan (Refund) ke Pembeli — GMV & Komisi otomatis dikurangi'
            : 'Dana diteruskan ke Penjual (Seller)';

        return response()->json([
            'success' => true,
            'message' => "Sengketa #{$invoiceCode} diselesaikan: {$label}."
        ]);
    }

    // 7. Pencairan Dana Penjual: Setujui & Unggah Bukti Transfer
    public function approvePayout(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'transfer_proof' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'admin_note'     => 'nullable|string|max:500',
        ]);

        $payout = Payout::with('shop')->findOrFail($id);
        if ($payout->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan penarikan dana ini sudah diproses sebelumnya.'
            ], 422);
        }

        $proofPath = null;
        if ($request->hasFile('transfer_proof')) {
            $proofPath = $request->file('transfer_proof')->store('payouts', 's3');
        }

        $payout->update([
            'status'         => 'approved',
            'transfer_proof' => $proofPath,
            'admin_note'     => $request->admin_note ?: 'Dana telah ditransfer ke rekening tujuan.',
            'processed_at'   => now(),
        ]);

        if ($payout->user_id) {
            AppNotification::send(
                $payout->user_id,
                'Pencairan Dana Berhasil Ditransfer!',
                "Penarikan saldo sebesar Rp " . number_format($payout->amount, 0, ',', '.') . " telah ditransfer oleh Admin ke rekening {$payout->bank_name} ({$payout->account_number} a.n {$payout->account_holder}).",
                'shop',
                '/analytics'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Pencairan dana berhasil dikonfirmasi dan notifikasi dikirim ke penjual!',
            'data'    => $payout,
        ]);
    }

    // 8. Pencairan Dana Penjual: Tolak & Kembalikan Saldo ke Penjual
    public function rejectPayout(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'admin_note' => 'required|string|max:500',
        ]);

        $payout = Payout::findOrFail($id);
        if ($payout->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan penarikan dana ini sudah diproses sebelumnya.'
            ], 422);
        }

        $payout->update([
            'status'       => 'rejected',
            'admin_note'   => $request->admin_note,
            'processed_at' => now(),
        ]);

        if ($payout->user_id) {
            AppNotification::send(
                $payout->user_id,
                'Pengajuan Penarikan Dana Ditolak',
                "Pengajuan penarikan Rp " . number_format($payout->amount, 0, ',', '.') . " ditolak Admin dan saldo dikembalikan ke dompet tokomu. Alasan: {$request->admin_note}",
                'shop',
                '/analytics'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan penarikan dana ditolak dan saldo otomatis dikembalikan ke penjual.',
            'data'    => $payout,
        ]);
    }

    // 9. Selesaikan Surat Peringatan / Cabut Pemblokiran Toko setelah Komunikasi dengan Seller
    public function resolveShopWarning(Request $request, $id)
    {
        $this->checkAdmin();

        $request->validate([
            'admin_note' => 'required|string|max:500',
        ]);

        $warning = ShopWarning::with('shop')->findOrFail($id);
        $warning->update([
            'is_resolved' => true,
            'resolved_at' => now(),
            'admin_note'  => $request->admin_note,
        ]);

        if ($warning->shop && $warning->shop->status === 'suspended') {
            $warning->shop->update([
                'status'           => 'approved',
                'rejection_reason' => null,
            ]);
        }

        if ($warning->seller_id) {
            $msg = "Admin KebunKita telah meninjau perbaikan toko \"{$warning->shop?->shop_name}\" dan mencabut status {$warning->level}. Catatan Admin: {$request->admin_note}";
            AppNotification::send($warning->seller_id, 'Status Peringatan / Blokir Dicabut', $msg, 'shop', '/analytics');

            if (class_exists(Message::class)) {
                Message::create([
                    'sender_id'   => auth()->id(),
                    'receiver_id' => $warning->seller_id,
                    'message'     => "✅ [PENCABUTAN PERINGATAN / PEMULIHAN TOKO]\n\n{$msg}",
                    'is_read'     => false,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Status peringatan dicabut dan toko dipulihkan!',
        ]);
    }

    // 10. Info Akun Admin & Daftar Peringatan Aktif untuk Seller
    public function sellerGovernanceStatus()
    {
        $userId = auth()->id();
        $admin = User::where('role', 'admin')->first(['id', 'name', 'email', 'avatar']);
        $warnings = Schema::hasTable('shop_warnings')
            ? ShopWarning::with('product:id,name')
                ->where('seller_id', $userId)
                ->orderBy('created_at', 'desc')
                ->get()
            : collect();

        return response()->json([
            'success'  => true,
            'admin'    => $admin,
            'warnings' => $warnings,
        ]);
    }
}