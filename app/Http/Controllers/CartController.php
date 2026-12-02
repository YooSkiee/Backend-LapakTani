<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use Illuminate\Http\Request;

class CartController extends Controller
{
    // Melihat isi keranjang milik user yang sedang login (beserta kategori & info pembayaran toko)
    public function index()
    {
        $carts = Cart::with(['product.category', 'product.shop'])
            ->where('user_id', auth()->id())
            ->get();

        return response()->json(['success' => true, 'data' => $carts]);
    }

    // Menambahkan produk ke keranjang
    public function store(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => 'required|integer|min:1'
        ]);

        $userId = auth()->id();

        // Cek apakah produk sudah ada di keranjang user ini
        $existingCart = Cart::where('user_id', $userId)
                            ->where('product_id', $request->product_id)
                            ->first();

        if ($existingCart) {
            // Kalau sudah ada, tambahkan saja jumlahnya (quantity)
            $existingCart->quantity += $request->quantity;
            $existingCart->save();
            $cart = $existingCart;
        } else {
            // Kalau belum ada, buat baru
            $cart = Cart::create([
                'user_id' => $userId,
                'product_id' => $request->product_id,
                'quantity' => $request->quantity
            ]);
        }

        return response()->json(['success' => true, 'message' => 'Masuk keranjang!', 'data' => $cart]);
    }

    // Mengupdate jumlah (quantity) item di keranjang
    public function update(Request $request, $id)
    {
        $request->validate([
            'quantity' => 'required|integer|min:1'
        ]);

        $cart = Cart::where('user_id', auth()->id())->where('id', $id)->first();
        
        if ($cart) {
            $cart->quantity = $request->quantity;
            $cart->save();
            return response()->json(['success' => true, 'message' => 'Jumlah berhasil diupdate', 'data' => $cart]);
        }

        return response()->json(['success' => false, 'message' => 'Item tidak ditemukan'], 404);
    }

    // Menghapus item dari keranjang
    public function destroy($id)
    {
        $cart = Cart::where('user_id', auth()->id())->where('id', $id)->first();
        
        if ($cart) {
            $cart->delete();
            return response()->json(['success' => true, 'message' => 'Dihapus dari keranjang']);
        }

        return response()->json(['success' => false, 'message' => 'Gagal menghapus'], 404);
    }
}