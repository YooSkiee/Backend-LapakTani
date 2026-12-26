<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Models\Category;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\DisputeController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PayoutController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Rute Publik
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/categories', function () {
    return response()->json([
        'success' => true,
        'data' => Category::orderBy('id', 'asc')->get(),
    ]);
});
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{id}', [ProductController::class, 'show']);
Route::post('/midtrans/callback', [OrderController::class, 'callback']);
Route::post('/webhooks/courier-completed', [OrderController::class, 'courierCompletedWebhook']);
Route::get('/products/{id}/reviews', [ReviewController::class, 'productReviews']);
Route::get('/shops/{sellerId}', [ShopController::class, 'showPublicShop']);

// Rute Terproteksi (Wajib Login)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    // Profil
    Route::get('/profile', [AuthController::class, 'getProfile']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);

    // Keranjang
    Route::get('/cart', [CartController::class, 'index']);
    Route::post('/cart', [CartController::class, 'store']);
    Route::put('/cart/{id}', [CartController::class, 'update']);
    Route::delete('/cart/{id}', [CartController::class, 'destroy']);

    // Checkout & Pesanan (Pembeli)
    Route::post('/checkout', [OrderController::class, 'checkout']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{id}', [OrderController::class, 'show']);
    Route::get('/my-orders', [OrderController::class, 'myOrders']);
    Route::get('/checkout/promo-preview', [OrderController::class, 'previewPromo']);
    Route::post('/orders/{id}/pay', [OrderController::class, 'retryPayment']);

    // Chat 2 Arah (Pembeli <-> Penjual)
    Route::get('/chat/contacts', [MessageController::class, 'contacts']);
    Route::get('/chat/{userId}', [MessageController::class, 'getMessages']);
    Route::post('/chat', [MessageController::class, 'sendMessage']);

    // Dashboard & Pesanan (Penjual)
    Route::get('/farmer/orders', [OrderController::class, 'incomingOrders']);
    Route::get('/incoming-orders', [OrderController::class, 'incomingOrders']);
    Route::put('/orders/{id}/status', [OrderController::class, 'updateStatus']);
    Route::get('/couriers', [OrderController::class, 'availableCouriers']);
    Route::put('/orders/{id}/assign-courier', [OrderController::class, 'assignCourier']);
    Route::get('/farmer-stats', [OrderController::class, 'farmerStats']);
    Route::get('/farmer/analytics', [OrderController::class, 'farmerAnalytics']);

    // Manajemen Produk Penjual
    Route::post('/products', [ProductController::class, 'storeProduct']);
    Route::delete('/products/{id}', [ProductController::class, 'deleteProduct']);
    Route::post('/products/{id}', [ProductController::class, 'updateProduct']);

    // Rute Etalase
    Route::get('/farmer/products', [ProductController::class, 'farmerProducts']);
    Route::post('/farmer/products', [ProductController::class, 'storeProduct']);
    Route::delete('/farmer/products/{id}', [ProductController::class, 'deleteProduct']);

    // Pendaftaran & Pengaturan Toko
    Route::get('/my-shop', [ShopController::class, 'myShop']);
    Route::post('/my-shop', [ShopController::class, 'updateMyShop']);
    Route::post('/shops/register', [ShopController::class, 'registerShop']);
    Route::post('/my-shop/payment', [ShopController::class, 'updatePaymentSettings']);

    // Komplain / Sengketa Pembeli
    Route::get('/my-disputes', [DisputeController::class, 'myDisputes']);
    Route::post('/disputes', [DisputeController::class, 'store']);

    // Admin Centre
    Route::get('/admin/dashboard', [AdminController::class, 'dashboard']);
    Route::put('/admin/shops/{id}/approve', [AdminController::class, 'approveShop']);
    Route::put('/admin/shops/{id}/reject', [AdminController::class, 'rejectShop']);
    Route::post('/admin/shops/{id}/delete', [AdminController::class, 'deleteShop']);
    Route::delete('/admin/products/{id}', [AdminController::class, 'deleteProduct']);
    Route::put('/admin/commission', [AdminController::class, 'updateCommission']);
    Route::put('/admin/disputes/{id}/resolve', [AdminController::class, 'resolveDispute']);
    Route::put('/admin/warnings/{id}/resolve', [AdminController::class, 'resolveShopWarning']);
    Route::get('/seller/governance', [AdminController::class, 'sellerGovernanceStatus']);

    // Manajemen Verifikasi Mitra Kurir (Admin)
    Route::get('/admin/couriers', [AdminController::class, 'couriers']);
    Route::put('/admin/couriers/{id}/approve', [AdminController::class, 'approveCourier']);
    Route::put('/admin/couriers/{id}/reject', [AdminController::class, 'rejectCourier']);

    // Ulasan Produk
    Route::get('/my-reviews', [ReviewController::class, 'myReviewedKeys']);
    Route::post('/reviews', [ReviewController::class, 'store']);

    // Notifikasi
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::put('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::put('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

    // Dompet & Penarikan Saldo Penjual
    Route::get('/farmer/payouts', [PayoutController::class, 'index']);
    Route::put('/farmer/bank-account', [PayoutController::class, 'updateBankAccount']);
    Route::put('/farmer/payouts/bank-account', [PayoutController::class, 'updateBankAccount']);
    Route::post('/farmer/payouts/bank-account', [PayoutController::class, 'updateBankAccount']);
    Route::post('/farmer/payouts', [PayoutController::class, 'requestPayout']);

    // Pencairan Dana Penjual (Admin)
    Route::post('/admin/payouts/{id}/approve', [AdminController::class, 'approvePayout']);
    Route::put('/admin/payouts/{id}/reject', [AdminController::class, 'rejectPayout']);
});