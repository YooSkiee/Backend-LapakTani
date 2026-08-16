<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Midtrans\Config;
use Midtrans\Snap;

class OrderController extends Controller
{
    public function index()
    {
        $orders = Order::where('user_id', auth()->id())
                    ->orderBy('created_at', 'desc') 
                    ->get();

        return response()->json([
            'success' => true,
            'data' => $orders
        ]);
    }

    public function checkout(Request $request)
    {
        $userId = auth()->id();

        // 1. Ambil semua isi keranjang pembeli ini
        $carts = Cart::with('product')->where('user_id', $userId)->get();

        if ($carts->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Keranjang kosong!'], 400);
        }

        // Pakai DB Transaction biar aman
        DB::beginTransaction();
        try {
            // 2. Hitung total harga
            $totalPrice = 0;
            foreach ($carts as $cart) {
                $totalPrice += $cart->product->price * $cart->quantity;
            }

            // 3. Buat Nota Pesanan (Order)
            $order = Order::create([
                'user_id' => $userId,
                'total_price' => $totalPrice,
                'status' => 'pending', 
                'payment_method' => $request->payment_method, 
                'payment_provider' => $request->payment_provider 
            ]);

            // 4. Pindahkan barang dari keranjang ke Order Item
            foreach ($carts as $cart) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $cart->product_id,
                    'quantity' => $cart->quantity,
                    'price' => $cart->product->price
                ]);

                // Kurangi stok produk milik petani
                $product = $cart->product;
                $product->stock -= $cart->quantity;
                $product->save();
            }

            // 5. Kosongkan keranjang belanja
            Cart::where('user_id', $userId)->delete();

            // --- AWAL INTEGRASI MIDTRANS ---
            // 6. Setup Konfigurasi Midtrans
            Config::$serverKey = env('MIDTRANS_SERVER_KEY');
            Config::$isProduction = env('MIDTRANS_IS_PRODUCTION', false);
            Config::$isSanitized = true;
            Config::$is3ds = true;

            // 7. Susun Data Transaksi untuk Dikirim ke Midtrans
            $params = array(
                'transaction_details' => array(
                    // Tambahkan time() agar ID transaksi selalu unik di mata Midtrans
                    'order_id' => $order->id . '-' . time(), 
                    'gross_amount' => (int) $totalPrice, 
                ),
                'customer_details' => array(
                    'first_name' => auth()->user()->name,
                    'email' => auth()->user()->email,
                    'phone' => auth()->user()->phone,
                ),
            );

            // 8. Minta "Snap Token" dari server Midtrans
            $snapToken = Snap::getSnapToken($params);
            // --- AKHIR INTEGRASI MIDTRANS ---

            DB::commit();

            // 9. Kembalikan response sukses berserta snap_token ke Frontend React
            return response()->json([
                'success' => true, 
                'message' => 'Checkout berhasil!',
                'order_id' => $order->id,
                'snap_token' => $snapToken 
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Gagal checkout: ' . $e->getMessage()], 500);
        }
    }

    public function incomingOrders()
    {
        // Ambil SEMUA pesanan lengkap dengan data asli pembeli dan barangnya
        $orders = \App\Models\Order::with(['items.product', 'user'])
        ->orderBy('created_at', 'desc')
        ->get();

        return response()->json([
            'success' => true,
            'data' => $orders
        ]);
    }
    public function updateStatus(Request $request, $id)
    {
        $order = Order::find($id);
        
        if ($order) {
            $order->status = $request->status;
            $order->save();
            return response()->json(['success' => true, 'message' => 'Status berhasil diubah!']);
        }

        return response()->json(['success' => false, 'message' => 'Pesanan tidak ditemukan'], 404);
    }

    // Fungsi untuk Dashboard Analitik Petani
    public function farmerStats()
    {
        $farmerId = auth()->id();
        $myProductIds = \App\Models\Product::where('farmer_id', $farmerId)->pluck('id');

        // 1. Total Pesanan (Hitung ID Order yang unik)
        $totalOrders = \App\Models\OrderItem::whereIn('product_id', $myProductIds)
            ->distinct('order_id')
            ->count('order_id');

        // 2. Total Omzet (Hanya hitung pesanan yang sudah dibayar/dikirim/selesai)
        $totalRevenue = \App\Models\OrderItem::whereIn('product_id', $myProductIds)
            ->whereHas('order', function ($query) {
                $query->whereIn('status', ['dibayar', 'dikirim', 'selesai']);
            })
            ->sum(\Illuminate\Support\Facades\DB::raw('price * quantity'));

        // 3. Merangking 3 Produk Paling Laris
        $topProducts = \App\Models\OrderItem::whereIn('product_id', $myProductIds)
            ->select('product_id', \Illuminate\Support\Facades\DB::raw('SUM(quantity) as total_sold'))
            ->groupBy('product_id')
            ->orderByDesc('total_sold')
            ->limit(3)
            ->with('product')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'total_orders' => $totalOrders,
                'total_revenue' => $totalRevenue ?: 0, // Cegah nilai null
                'top_products' => $topProducts
            ]
        ]);
    }

    // Fungsi show sudah digabung menjadi satu yang paling lengkap dengan relasi
    public function show($id)
    {
        // Cari pesanan berdasarkan ID, dan pastikan itu milik user yang sedang login
        $order = Order::with(['items.product', 'user'])
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Nota tidak ditemukan atau Anda tidak memiliki akses.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $order
        ]);
    }

    // --- FUNGSI WEBHOOK / CALLBACK DARI MIDTRANS ---
    public function callback(Request $request)
    {
        $serverKey = env('MIDTRANS_SERVER_KEY');
        
        // 1. Midtrans mengirimkan kunci rahasia (signature_key). Kita harus verifikasi agar tidak di-hack orang.
        $hashed = hash("sha512", $request->order_id . $request->status_code . $request->gross_amount . $serverKey);

        // 2. Jika kuncinya cocok, berarti ini benar-benar pesan asli dari Midtrans
        if ($hashed == $request->signature_key) {
            
            // 3. Status transaksi dari Midtrans (settlement/capture = berhasil dibayar)
            if ($request->transaction_status == 'capture' || $request->transaction_status == 'settlement') {
                
                // Ingat kan? Kemarin kita kirim order_id pakai format: "16-1786629041"
                // Kita harus pecah teksnya untuk mengambil angka "16" saja.
                $realOrderId = explode('-', $request->order_id)[0]; 
                
                // Cari pesanan di database lalu ubah statusnya
                $order = Order::find($realOrderId);
                if ($order) {
                    $order->status = 'dibayar';
                    $order->save();
                }
            }
        }
        
        // Wajib mengembalikan pesan ke Midtrans agar sistem mereka tidak mengira server kita mati
        return response()->json(['message' => 'Callback diterima bro!']);
    }

    public function myOrders()
    {
        // Ambil ID user yang sedang login saat ini (misal: ID si Oyoy)
        $userId = auth()->id();

        // Cari pesanan yang user_id-nya cocok dengan ID pembeli
        $orders = \App\Models\Order::where('user_id', $userId)
            ->with('items.product') // Bawa sekalian data barangnya
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $orders
        ]);
    }

    public function farmerAnalytics()
    {
        // 1. Hitung Total Cuan (Hanya pesanan yang lunas/dikirim/selesai)
        $totalRevenue = \App\Models\Order::whereIn('status', ['dibayar', 'dikirim', 'selesai'])->sum('total_price');

        // 2. Hitung Total Pesanan Lunas
        $totalOrders = \App\Models\Order::whereIn('status', ['dibayar', 'dikirim', 'selesai'])->count();

        // 3. Hitung Pesanan yang belum dibayar
        $pendingOrders = \App\Models\Order::where('status', 'pending')->count();

        // 4. Ambil 5 Pesanan Terakhir untuk ditampilkan di ringkasan
        $recentOrders = \App\Models\Order::with('user')
            ->orderBy('created_at', 'desc')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'total_revenue' => $totalRevenue,
                'total_orders' => $totalOrders,
                'pending_orders' => $pendingOrders,
                'recent_orders' => $recentOrders
            ]
        ]);
    }
}