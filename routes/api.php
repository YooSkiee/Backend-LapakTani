<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Rute Publik (Tanpa Login)
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/products', [ProductController::class, 'index']); 
Route::get('/products/{id}', [ProductController::class, 'show']);
Route::post('/midtrans/callback', [OrderController::class, 'callback']);

// Rute Terlindungi (Wajib Login)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    
    // Profil
    Route::get('/profile', [AuthController::class, 'getProfile']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);

    // Keranjang
    Route::get('/cart', [CartController::class, 'index']);
    Route::post('/cart', [CartController::class, 'store']);
    Route::delete('/cart/{id}', [CartController::class, 'destroy']);

    // Checkout & Pesanan (Pembeli)
    Route::post('/checkout', [OrderController::class, 'checkout']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{id}', [OrderController::class, 'show']);
    Route::get('/my-orders', [OrderController::class, 'myOrders']); // Riwayat Pesanan Pembeli

    // Dashboard & Pesanan (Petani)
    Route::get('/farmer/orders', [OrderController::class, 'incomingOrders']);
    Route::get('/incoming-orders', [OrderController::class, 'incomingOrders']);
    Route::put('/orders/{id}/status', [OrderController::class, 'updateStatus']);
    Route::get('/farmer-stats', [OrderController::class, 'farmerStats']);
    Route::get('/farmer/analytics', [OrderController::class, 'farmerAnalytics']); // Cuan Petani
    
    // Manajemen Produk Petani (Diperbaiki ke folder Api)
    Route::post('/products', [ProductController::class, 'store']); 
    Route::delete('/products/{id}', [ProductController::class, 'destroy']);
    Route::post('/products/{id}', [ProductController::class, 'update']); // Sudah ditambah garis miring
    
    // Rute Etalase (Sekarang pakai ProductController yang di dalam folder Api)
    Route::get('/farmer/products', [ProductController::class, 'farmerProducts']);
    Route::post('/farmer/products', [ProductController::class, 'storeProduct']);
    Route::delete('/farmer/products/{id}', [ProductController::class, 'deleteProduct']);
});