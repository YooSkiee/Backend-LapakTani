<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Dispute;
use App\Models\Order;
use Illuminate\Http\Request;

class DisputeController extends Controller
{
    // Pembeli mengajukan komplain / sengketa transaksi
    public function store(Request $request)
    {
        $request->validate([
            'order_id'       => 'required|exists:orders,id',
            'reason'         => 'required|string|max:150',
            'description'    => 'required|string|max:1000',
            'evidence_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $order = Order::with('items.product')
            ->where('id', $request->order_id)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        // Cek apakah pesanan ini sudah pernah disengketakan
        $existing = Dispute::where('order_id', $order->id)->first();
        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan ini sudah memiliki laporan sengketa aktif.'
            ], 422);
        }

        $imagePath = null;
        if ($request->hasFile('evidence_image')) {
            $imagePath = $request->file('evidence_image')->store('disputes', 'public');
        }

        $dispute = Dispute::create([
            'order_id'       => $order->id,
            'buyer_id'       => auth()->id(),
            'reason'         => $request->reason,
            'description'    => $request->description,
            'evidence_image' => $imagePath,
            'status'         => 'open',
        ]);

        // Kirim notifikasi ke penjual pemilik produk pada pesanan yang dikomplain
        $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);
        $buyerName = auth()->user()?->name ?? 'Pembeli';

        $sellerIds = $order->items
            ->map(fn($item) => $item->product?->farmer_id ?? $item->product?->user_id ?? null)
            ->filter()
            ->unique();

        foreach ($sellerIds as $sellerId) {
            AppNotification::send(
                $sellerId,
                "Komplain Baru pada {$invoiceCode}",
                "Pembeli {$buyerName} mengajukan komplain pada pesanan {$invoiceCode} dengan alasan: \"{$request->reason}\". Laporan sedang ditinjau Admin KebunKita.",
                'order',
                '/incoming-orders'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Laporan sengketa berhasil dikirim! Admin KebunKita akan segera meninjau.',
            'data'    => $dispute
        ], 201);
    }

    // Daftar sengketa milik pembeli yang login
    public function myDisputes()
    {
        $disputes = Dispute::with('order')
            ->where('buyer_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $disputes
        ]);
    }
}