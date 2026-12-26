<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Shop;
use App\Models\ShopWarning;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayoutController extends Controller
{
    private function calculateSellerWallet($sellerId, $shop = null)
    {
        $shopId = $shop?->id;
        $commissionRate = (float) (DB::table('settings')->where('key', 'commission_rate')->value('value') ?? 5);

        $orders = Order::with(['items.product', 'dispute'])
            ->where('status', '!=', 'pending')
            ->whereHas('items.product', function ($q) use ($sellerId) {
                $q->where('farmer_id', $sellerId);
            })
            ->get();

        $totalEarnedNet = 0;
        $escrowHeldNet = 0;
        $totalCommissionCut = 0;

        foreach ($orders as $order) {
            $myGross = $order->items
                ->filter(fn($item) => (int) ($item->product?->farmer_id) === (int) $sellerId)
                ->sum(fn($item) => (float) $item->price * (int) $item->quantity);

            if ($myGross <= 0) continue;

            $disputeStatus = $order->dispute?->status;

            if ($disputeStatus === 'resolved_refund') {
                continue;
            }

            $fee = ($myGross * $commissionRate) / 100;
            $net = $myGross - $fee;

            if ($order->status === 'selesai' && $disputeStatus !== 'open') {
                $totalEarnedNet += $net;
                $totalCommissionCut += $fee;
            } else {
                $escrowHeldNet += $net;
            }
        }

        $payouts = Payout::where(function ($q) use ($sellerId, $shopId) {
                $q->where('user_id', $sellerId);
                if ($shopId) {
                    $q->orWhere('shop_id', $shopId);
                }
            })
            ->orderBy('created_at', 'desc')
            ->get();

        $withdrawnApproved = (float) $payouts->where('status', 'approved')->sum('amount');
        $withdrawnPending  = (float) $payouts->where('status', 'pending')->sum('amount');
        $availableBalance  = max(0, $totalEarnedNet - $withdrawnApproved - $withdrawnPending);

        $schedule = $this->checkWithdrawEligibility($shop, $payouts);

        return [
            'commission_rate'     => $commissionRate,
            'total_earned_net'    => round($totalEarnedNet, 2),
            'escrow_held_net'     => round($escrowHeldNet, 2),
            'total_commission'    => round($totalCommissionCut, 2),
            'withdrawn_approved'  => round($withdrawnApproved, 2),
            'withdrawn_pending'   => round($withdrawnPending, 2),
            'available_balance'   => round($availableBalance, 2),
            'min_withdraw'        => 100001,
            'can_withdraw_now'    => $schedule['can_withdraw_now'],
            'next_withdraw_date'  => $schedule['next_withdraw_date'],
            'days_remaining'      => $schedule['days_remaining'],
            'schedule_reason'     => $schedule['reason'],
            'payouts'             => $payouts,
        ];
    }

    private function checkWithdrawEligibility($shop, $payouts)
    {
        if (!$shop || !$shop->bank_name || !$shop->account_number || !$shop->account_holder) {
            return [
                'can_withdraw_now'   => false,
                'next_withdraw_date' => null,
                'days_remaining'     => null,
                'reason'             => 'Atur rekening bank / E-Wallet toko terlebih dahulu di menu Rekening Toko.',
            ];
        }

        if ($shop->status !== 'approved') {
            return [
                'can_withdraw_now'   => false,
                'next_withdraw_date' => null,
                'days_remaining'     => null,
                'reason'             => 'Toko Anda masih menunggu verifikasi Admin sebelum dapat melakukan penarikan dana.',
            ];
        }

        $hasPendingPayout = $payouts->contains(fn($p) => $p->status === 'pending');
        if ($hasPendingPayout) {
            return [
                'can_withdraw_now'   => false,
                'next_withdraw_date' => null,
                'days_remaining'     => null,
                'reason'             => 'Anda masih memiliki pengajuan penarikan dana yang menunggu diproses Admin.',
            ];
        }

        return [
            'can_withdraw_now'   => true,
            'next_withdraw_date' => now()->toIso8601String(),
            'days_remaining'     => 0,
            'reason'             => 'Saldo siap ditarik ke rekening toko terdaftar.',
        ];
    }

    public function index()
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Admin tidak memiliki dompet penjual.'
            ], 403);
        }

        $sellerId = $user->id;
        $shop = Shop::where('user_id', $sellerId)->first();

        $wallet = $this->calculateSellerWallet($sellerId, $shop);

        $warnings = ShopWarning::with(['product:id,name'])
            ->where(function ($q) use ($sellerId, $shop) {
                $q->where('seller_id', $sellerId);
                if ($shop) {
                    $q->orWhere('shop_id', $shop->id);
                }
            })
            ->orderBy('created_at', 'desc')
            ->get();

        $admin = User::where('role', 'admin')->orderBy('id', 'asc')->first(['id', 'name']);

        return response()->json([
            'success'  => true,
            'shop'     => [
                'id'               => $shop?->id,
                'shop_name'        => $shop?->shop_name ?? $user->name,
                'status'           => $shop?->status ?? 'pending',
                'rejection_reason' => $shop?->rejection_reason ?? '',
                'bank_name'        => $shop?->bank_name ?? '',
                'account_number'   => $shop?->account_number ?? '',
                'account_holder'   => $shop?->account_holder ?? '',
                'created_at'       => $shop?->created_at,
                'updated_at'       => $shop?->updated_at,
            ],
            'wallet'   => $wallet,
            'warnings' => $warnings,
            'admin_id' => $admin?->id,
            'admin'    => $admin,
        ]);
    }

    public function updateBankAccount(Request $request)
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Admin tidak dapat mengatur rekening toko.'
            ], 403);
        }

        $request->validate([
            'bank_name'      => 'required|string|max:100',
            'account_number' => 'required|string|max:50',
            'account_holder' => 'required|string|max:100',
        ]);

        $shop = Shop::firstOrCreate(
            ['user_id' => $user->id],
            [
                'shop_name' => $user->name . ' Store',
                'address'   => $user->address ?? '-',
                'phone'     => $user->phone ?? '-',
                'status'    => 'pending',
            ]
        );

        $shop->update([
            'bank_name'       => trim($request->bank_name),
            'account_number'  => trim($request->account_number),
            'account_holder'  => trim($request->account_holder),
            'accept_transfer' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Rekening pencairan dana toko berhasil disimpan!',
            'data'    => $shop->fresh(),
        ]);
    }

    public function requestPayout(Request $request)
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Admin tidak dapat mengajukan penarikan dana penjual.'
            ], 403);
        }

        $request->validate([
            'amount'         => 'required|numeric|gt:100000',
            'bank_name'      => 'nullable|string|max:100',
            'account_number' => 'nullable|string|max:50',
            'account_holder' => 'nullable|string|max:100',
        ], [
            'amount.gt' => 'Minimal jumlah penarikan dana adalah di atas Rp 100.000.',
        ]);

        $sellerId = $user->id;
        $shop = Shop::where('user_id', $sellerId)->first();

        if (!$shop) {
            return response()->json([
                'success' => false,
                'message' => 'Data toko belum ditemukan. Silakan lengkapi pendaftaran toko terlebih dahulu.'
            ], 422);
        }

        if ($shop->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Toko Anda belum diverifikasi Admin sehingga belum dapat mengajukan penarikan dana.'
            ], 403);
        }

        $hasActiveBlock = ShopWarning::where('shop_id', $shop->id)
            ->where('level', 'blocked')
            ->where('is_resolved', false)
            ->exists();

        if ($shop->status === 'suspended' || $hasActiveBlock) {
            return response()->json([
                'success' => false,
                'message' => 'Penarikan dana ditangguhkan karena toko Anda sedang diblokir sementara. Silakan hubungi Admin KebunKita.'
            ], 403);
        }

        $bankName      = trim($request->bank_name ?? $shop->bank_name ?? '');
        $accountNumber = trim($request->account_number ?? $shop->account_number ?? '');
        $accountHolder = trim($request->account_holder ?? $shop->account_holder ?? '');

        if (!$bankName || !$accountNumber || !$accountHolder) {
            return response()->json([
                'success' => false,
                'message' => 'Atur Rekening Toko (Bank/E-Wallet, Nomor Rekening, dan Atas Nama) terlebih dahulu sebelum menarik dana.'
            ], 422);
        }

        if (empty($shop->bank_name) || empty($shop->account_number)) {
            $shop->update([
                'bank_name'      => $bankName,
                'account_number' => $accountNumber,
                'account_holder' => $accountHolder,
            ]);
            $shop->refresh();
        }

        $wallet = $this->calculateSellerWallet($sellerId, $shop);

        if (!$wallet['can_withdraw_now']) {
            return response()->json([
                'success' => false,
                'message' => $wallet['schedule_reason'],
            ], 422);
        }

        $amount = (float) $request->amount;

        if ($amount <= 100000) {
            return response()->json([
                'success' => false,
                'message' => 'Minimal jumlah penarikan dana adalah di atas Rp 100.000.'
            ], 422);
        }

        if ($amount > $wallet['available_balance']) {
            return response()->json([
                'success' => false,
                'message' => 'Saldo aktif tidak mencukupi. Maksimal penarikan: Rp ' . number_format($wallet['available_balance'], 0, ',', '.')
            ], 422);
        }

        $payout = Payout::create([
            'user_id'        => $sellerId,
            'shop_id'        => $shop->id,
            'amount'         => $amount,
            'bank_name'      => $bankName,
            'account_number' => $accountNumber,
            'account_holder' => $accountHolder,
            'status'         => 'pending',
        ]);

        $admins = User::where('role', 'admin')->pluck('id');
        foreach ($admins as $adminId) {
            AppNotification::send(
                $adminId,
                'Pengajuan Pencairan Dana Penjual',
                "Toko \"{$shop->shop_name}\" mengajukan penarikan dana sebesar Rp " . number_format($amount, 0, ',', '.') . " ke {$bankName} ({$accountNumber}).",
                'shop',
                '/admin'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan penarikan dana berhasil dikirim! Menunggu transfer dari Admin KebunKita.',
            'data'    => $payout,
        ], 201);
    }
}