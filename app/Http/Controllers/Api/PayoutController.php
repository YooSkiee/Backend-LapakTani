<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Shop;
use App\Models\ShopWarning;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayoutController extends Controller
{
    /**
     * Hitung rincian saldo & jadwal kelayakan penarikan toko
     */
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

        // Cek jadwal penarikan 1x dalam 7 hari
        $schedule = $this->checkWeeklyWithdrawSchedule($shop, $payouts);

        return [
            'commission_rate'     => $commissionRate,
            'total_earned_net'    => round($totalEarnedNet, 2),
            'escrow_held_net'     => round($escrowHeldNet, 2),
            'total_commission'    => round($totalCommissionCut, 2),
            'withdrawn_approved'  => round($withdrawnApproved, 2),
            'withdrawn_pending'   => round($withdrawnPending, 2),
            'available_balance'   => round($availableBalance, 2),
            'min_withdraw'        => 100001, // Di atas Rp 100.000
            'can_withdraw_now'    => $schedule['can_withdraw_now'],
            'next_withdraw_date'  => $schedule['next_withdraw_date'],
            'days_remaining'      => $schedule['days_remaining'],
            'schedule_reason'     => $schedule['reason'],
            'payouts'             => $payouts,
        ];
    }

    /**
     * Validasi aturan penarikan sekali dalam seminggu (7 hari):
     * - Penarikan pertama: minimal 7 hari setelah toko & rekening didaftarkan
     * - Penarikan berikutnya: minimal 7 hari setelah pengajuan penarikan terakhir (pending/approved)
     */
    private function checkWeeklyWithdrawSchedule($shop, $payouts)
    {
        if (!$shop || !$shop->bank_name || !$shop->account_number || !$shop->account_holder) {
            return [
                'can_withdraw_now'   => false,
                'next_withdraw_date' => null,
                'days_remaining'     => null,
                'reason'             => 'Atur rekening bank / E-Wallet toko terlebih dahulu di menu Rekening Toko.',
            ];
        }

        // Ambil pengajuan penarikan aktif/berhasil terakhir (yang ditolak tidak menghanguskan jatah minggu)
        $lastValidPayout = $payouts->first(fn($p) => in_array($p->status, ['pending', 'approved']));

        // Patokan waktu: jika sudah pernah tarik -> dari tanggal tarik terakhir; jika belum -> dari tanggal daftar toko/rekening
        $anchorDate = $lastValidPayout
            ? Carbon::parse($lastValidPayout->created_at)
            : Carbon::parse($shop->updated_at ?? $shop->created_at);

        $nextEligibleDate = $anchorDate->copy()->addDays(7);
        $now = Carbon::now();

        if ($now->lt($nextEligibleDate)) {
            $daysLeft = max(1, (int) ceil($now->diffInHours($nextEligibleDate) / 24));
            $formattedDate = $nextEligibleDate->locale('id')->translatedFormat('l, d M Y H:i');

            $reason = $lastValidPayout
                ? "Penarikan hanya dapat dilakukan 1 kali dalam seminggu. Jadwal penarikan berikutnya pada {$formattedDate}."
                : "Akun toko & rekening baru terdaftar. Penarikan pertama dapat diajukan 7 hari setelah pendaftaran, mulai {$formattedDate}.";

            return [
                'can_withdraw_now'   => false,
                'next_withdraw_date' => $nextEligibleDate->toIso8601String(),
                'days_remaining'     => $daysLeft,
                'reason'             => $reason,
            ];
        }

        return [
            'can_withdraw_now'   => true,
            'next_withdraw_date' => $now->toIso8601String(),
            'days_remaining'     => 0,
            'reason'             => 'Jadwal penarikan mingguan sudah tersedia.',
        ];
    }

    // 1. Ambil Ringkasan Saldo, Jadwal Mingguan, Status Peringatan (SP), & Riwayat Penarikan
    public function index()
    {
        $user = auth()->user();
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
                'status'           => $shop?->status ?? 'approved',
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

    // 2. Simpan / Perbarui Rekening Pencairan Penjual
    public function updateBankAccount(Request $request)
    {
        $request->validate([
            'bank_name'      => 'required|string|max:100',
            'account_number' => 'required|string|max:50',
            'account_holder' => 'required|string|max:100',
        ]);

        $user = auth()->user();
        $shop = Shop::firstOrCreate(
            ['user_id' => $user->id],
            [
                'shop_name' => $user->name,
                'address'   => $user->address ?? '-',
                'phone'     => $user->phone ?? '-',
                'status'    => 'approved',
            ]
        );

        $shop->update([
            'bank_name'      => trim($request->bank_name),
            'account_number' => trim($request->account_number),
            'account_holder' => trim($request->account_holder),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Rekening pencairan dana berhasil disimpan! Penarikan dapat dilakukan 7 hari setelah pendaftaran rekening.',
            'data'    => $shop,
        ]);
    }

    // 3. Ajukan Penarikan Saldo (Withdraw)
    public function requestPayout(Request $request)
    {
        $request->validate([
            'amount'         => 'required|numeric|gt:100000',
            'bank_name'      => 'nullable|string|max:100',
            'account_number' => 'nullable|string|max:50',
            'account_holder' => 'nullable|string|max:100',
        ], [
            'amount.gt' => 'Minimal jumlah penarikan dana adalah di atas Rp 100.000.',
        ]);

        $user = auth()->user();
        $sellerId = $user->id;
        $shop = Shop::where('user_id', $sellerId)->first();

        if (!$shop) {
            return response()->json([
                'success' => false,
                'message' => 'Data toko belum ditemukan. Silakan lengkapi pendaftaran toko terlebih dahulu.'
            ], 422);
        }

        // Cek apakah toko sedang diblokir aktif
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

        // Jika seller baru pertama kali mengisi rekening lewat modal ini, simpan & kunci masa tunggu 7 hari
        $isFirstTimeBankSetup = empty($shop->bank_name) || empty($shop->account_number);
        if ($isFirstTimeBankSetup) {
            $shop->update([
                'bank_name'      => $bankName,
                'account_number' => $accountNumber,
                'account_holder' => $accountHolder,
            ]);
            $shop->refresh();
        }

        $wallet = $this->calculateSellerWallet($sellerId, $shop);

        // Validasi aturan 1x dalam 7 hari (setelah daftar toko/rekening atau penarikan terakhir)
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

        // Kirim notifikasi ke seluruh akun Admin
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