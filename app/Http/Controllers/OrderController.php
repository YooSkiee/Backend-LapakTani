<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Midtrans\Config;
use Midtrans\Snap;

class OrderController extends Controller
{
    public function index()
    {
        $orders = Order::with(['items.product.shop', 'items.product.farmer.shop'])
            ->where('user_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $orders,
        ]);
    }

    /**
     * Susun katalog voucher pembeli (sistem dual-slot ala Shopee):
     * - Maksimal 1 Voucher Gratis Ongkir (dipilih salah satu jika memenuhi >1 syarat)
     * - Maksimal 1 Voucher Potongan Harga Produk (bisa digabung bersamaan dengan Gratis Ongkir)
     */
    private function calculateBuyerPromoDiscount(
        int $userId,
        int $subtotal,
        int $shippingCost = 0,
        ?string $selectedShippingVoucherCode = null,
        ?string $selectedDiscountVoucherCode = null
    ): array {
        $validOrdersQuery = Order::where('user_id', $userId)
            ->whereIn('status', ['dibayar', 'dikirim', 'selesai'])
            ->whereDoesntHave('dispute', function ($q) {
                $q->where('status', 'resolved_refund');
            });

        $completedCount = (clone $validOrdersQuery)->count();
        $nextOrderNumber = $completedCount + 1;

        $allVouchers = [];

        // 1. Voucher Pengguna Baru Gratis Ongkir
        $isNewUserEligible = ($completedCount === 0);
        $allVouchers[] = [
            'code'              => 'NEW_USER_FREE_SHIPPING',
            'type'              => 'free_shipping',
            'category_tag'      => 'PENGGUNA BARU',
            'badge'             => 'Gratis Ongkir',
            'title'             => 'Gratis Ongkir Pengguna Baru',
            'min_spend_label'   => 'Min. Blj Rp 0',
            'description'       => 'Gratis 100% ongkos kirim khusus pesanan pertamamu.',
            'percent'           => 0,
            'amount'            => max(0, $shippingCost),
            'eligible'          => $isNewUserEligible,
            'ineligible_reason' => $isNewUserEligible
                ? null
                : 'Voucher khusus pengguna baru pada transaksi pertama.',
        ];

        // 2. Voucher Diskon 3% Min. Belanja Rp 100.000
        $minSpend100k = 100000;
        $isMin100kEligible = ($subtotal >= $minSpend100k);
        $shortfall100k = max(0, $minSpend100k - $subtotal);
        $discount3PctAmount = (int) round(($subtotal * 3) / 100);
        $allVouchers[] = [
            'code'              => 'DISCOUNT_3PCT_100K',
            'type'              => 'product_discount',
            'category_tag'      => 'SEMUA KATEGORI',
            'badge'             => 'Diskon 3%',
            'title'             => 'Diskon 3%',
            'min_spend_label'   => 'Min. Blj Rp 100RB',
            'description'       => 'Potongan 3% untuk pembelian minimal Rp 100.000 ke atas.',
            'percent'           => 3,
            'amount'            => $discount3PctAmount,
            'eligible'          => $isMin100kEligible,
            'ineligible_reason' => $isMin100kEligible
                ? null
                : 'Belanja Rp ' . number_format($shortfall100k, 0, ',', '.') . ' lagi untuk memakai voucher ini.',
        ];

        // 3. Voucher Gratis Ongkir Min. Belanja Rp 150.000
        $minSpend150k = 150000;
        $isMin150kEligible = ($subtotal >= $minSpend150k);
        $shortfall150k = max(0, $minSpend150k - $subtotal);
        $allVouchers[] = [
            'code'              => 'FREE_SHIPPING_150K',
            'type'              => 'free_shipping',
            'category_tag'      => 'SEMUA KATEGORI',
            'badge'             => 'Gratis Ongkir s.d. Rp 10RB',
            'title'             => 'Gratis Ongkir s.d. Rp 10.000',
            'min_spend_label'   => 'Min. Blj Rp 150RB',
            'description'       => 'Potongan ongkos kirim hingga Rp 10.000 untuk belanja min. Rp 150.000.',
            'percent'           => 0,
            'amount'            => min(10000, max(0, $shippingCost)),
            'eligible'          => $isMin150kEligible,
            'ineligible_reason' => $isMin150kEligible
                ? null
                : 'Belanja Rp ' . number_format($shortfall150k, 0, ',', '.') . ' lagi untuk memakai voucher ini.',
        ];

        $eligibleVouchers = array_values(array_filter($allVouchers, fn($v) => $v['eligible']));
        $ineligibleVouchers = array_values(array_filter($allVouchers, fn($v) => !$v['eligible']));

        $eligibleShippingVouchers = array_values(array_filter(
            $eligibleVouchers,
            fn($v) => $v['type'] === 'free_shipping'
        ));
        $eligibleDiscountVouchers = array_values(array_filter(
            $eligibleVouchers,
            fn($v) => $v['type'] === 'product_discount'
        ));

        // Pilih maksimal 1 voucher Gratis Ongkir
        $activeShippingVoucher = null;
        if (!empty($eligibleShippingVouchers)) {
            if ($selectedShippingVoucherCode === 'NONE') {
                $activeShippingVoucher = null;
            } elseif ($selectedShippingVoucherCode) {
                foreach ($eligibleShippingVouchers as $v) {
                    if ($v['code'] === $selectedShippingVoucherCode) {
                        $activeShippingVoucher = $v;
                        break;
                    }
                }
            } else {
                usort($eligibleShippingVouchers, fn($a, $b) => $b['amount'] <=> $a['amount']);
                $activeShippingVoucher = $eligibleShippingVouchers[0];
            }
        }

        // Pilih maksimal 1 voucher Potongan Harga Produk (bisa dipakai bersamaan)
        $activeDiscountVoucher = null;
        if (!empty($eligibleDiscountVouchers)) {
            if ($selectedDiscountVoucherCode === 'NONE') {
                $activeDiscountVoucher = null;
            } elseif ($selectedDiscountVoucherCode) {
                foreach ($eligibleDiscountVouchers as $v) {
                    if ($v['code'] === $selectedDiscountVoucherCode) {
                        $activeDiscountVoucher = $v;
                        break;
                    }
                }
            } else {
                usort($eligibleDiscountVouchers, fn($a, $b) => $b['amount'] <=> $a['amount']);
                $activeDiscountVoucher = $eligibleDiscountVouchers[0];
            }
        }

        $freeShippingVoucherDiscount = $activeShippingVoucher
            ? max(0, (int) $activeShippingVoucher['amount'])
            : 0;
        $promoPercent = $activeDiscountVoucher
            ? (int) $activeDiscountVoucher['percent']
            : 0;
        $promoDiscount = $activeDiscountVoucher
            ? max(0, (int) $activeDiscountVoucher['amount'])
            : 0;

        $activeLabels = array_values(array_filter([
            $activeShippingVoucher['title'] ?? null,
            $activeDiscountVoucher['title'] ?? null,
        ]));
        $combinedLabel = !empty($activeLabels) ? implode(' + ', $activeLabels) : null;

        return [
            'promo_percent'                  => $promoPercent,
            'promo_discount'                 => $promoDiscount,
            'free_shipping_voucher_discount' => $freeShippingVoucherDiscount,
            'promo_label'                    => $combinedLabel,
            'shipping_voucher_label'         => $activeShippingVoucher['title'] ?? null,
            'discount_voucher_label'         => $activeDiscountVoucher['title'] ?? null,
            'active_shipping_voucher'        => $activeShippingVoucher,
            'active_discount_voucher'        => $activeDiscountVoucher,
            'active_voucher'                 => $activeDiscountVoucher ?? $activeShippingVoucher,
            'all_vouchers'                   => $allVouchers,
            'eligible_vouchers'              => $eligibleVouchers,
            'ineligible_vouchers'            => $ineligibleVouchers,
            'completed_orders'               => $completedCount,
            'next_order_number'              => $nextOrderNumber,
        ];
    }

    public function previewPromo(Request $request)
    {
        $subtotal = max(0, (int) $request->query('subtotal', 0));
        $shippingCost = max(0, (int) $request->query('shipping_cost', 0));
        $shippingVoucherCode = $request->query('shipping_voucher_code');
        $discountVoucherCode = $request->query('discount_voucher_code');

        $promo = $this->calculateBuyerPromoDiscount(
            (int) auth()->id(),
            $subtotal,
            $shippingCost,
            $shippingVoucherCode,
            $discountVoucherCode
        );

        return response()->json([
            'success' => true,
            'data'    => $promo,
        ]);
    }

    private function calculateHaversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $r * $c;
    }

    private function parseAddressParts(?string $addr): array
    {
        $lower = strtolower($addr ?? '');
        preg_match('/(?:kel\.?|kelurahan|desa)\s+([^,]+)/', $lower, $kelMatch);
        preg_match('/(?:kec\.?|kecamatan)\s+([^,]+)/', $lower, $kecMatch);
        preg_match('/(?:kota|kab\.?|kabupaten)\s+([^,]+)/', $lower, $kotaMatch);

        return [
            'kel'  => isset($kelMatch[1]) ? trim($kelMatch[1]) : '',
            'kec'  => isset($kecMatch[1]) ? trim($kecMatch[1]) : '',
            'kota' => isset($kotaMatch[1]) ? trim($kotaMatch[1]) : '',
            'raw'  => $lower,
        ];
    }

    private function calculateShippingAndFees(
        $buyer,
        $seller,
        $shop,
        ?string $courierCode,
        int $subtotal,
        ?float $clientDistanceKm = null
    ): array {
        $buyerAddress = $buyer->address ?? '';
        $sellerAddress = $shop->address ?? ($seller->address ?? '');

        $distanceKm = null;

        $buyerLat = $buyer->latitude ?? null;
        $buyerLng = $buyer->longitude ?? null;
        $sellerLat = $shop->latitude ?? ($seller->latitude ?? null);
        $sellerLng = $shop->longitude ?? ($seller->longitude ?? null);

        if ($buyerLat && $buyerLng && $sellerLat && $sellerLng) {
            $distanceKm = $this->calculateHaversineKm(
                (float) $buyerLat,
                (float) $buyerLng,
                (float) $sellerLat,
                (float) $sellerLng
            );
        } elseif ($clientDistanceKm !== null && $clientDistanceKm > 0) {
            $distanceKm = $clientDistanceKm;
        } elseif ($buyerAddress !== '' && $sellerAddress !== '') {
            $b = $this->parseAddressParts($buyerAddress);
            $s = $this->parseAddressParts($sellerAddress);

            if ($b['kel'] !== '' && $s['kel'] !== '' && $b['kel'] === $s['kel']) {
                $distanceKm = 2.0;
            } elseif ($b['kec'] !== '' && $s['kec'] !== '' && $b['kec'] === $s['kec']) {
                $distanceKm = 3.8;
            } elseif (
                ($b['kota'] !== '' && $s['kota'] !== '' && $b['kota'] === $s['kota']) ||
                (str_contains($b['raw'], 'medan') && str_contains($s['raw'], 'medan'))
            ) {
                $distanceKm = 9.5;
            } elseif (
                (str_contains($b['raw'], 'medan') || str_contains($b['raw'], 'deli serdang') || str_contains($b['raw'], 'binjai')) &&
                (str_contains($s['raw'], 'medan') || str_contains($s['raw'], 'deli serdang') || str_contains($s['raw'], 'binjai'))
            ) {
                $distanceKm = 22.0;
            }
        } elseif (str_contains(strtolower($buyerAddress), 'medan') && $sellerAddress === '') {
            $distanceKm = 4.2;
        }

        $courier = strtolower($courierCode ?? 'reguler');
        $addrLower = strtolower($buyerAddress);

        if ($distanceKm !== null && $distanceKm <= 5.0) {
            $kmFormatted = number_format($distanceKm, 1, ',', '');
            $zoneRates = [
                'reguler' => ['label' => "Kurir Kebun Hemat (± {$kmFormatted} km • 1 Hari)", 'cost' => 3000],
                'instan'  => ['label' => "Kurir Kebun Instan (± {$kmFormatted} km • 1-2 Jam)", 'cost' => 4500],
            ];
        } elseif ($distanceKm !== null && $distanceKm <= 15.0) {
            $kmFormatted = number_format($distanceKm, 1, ',', '');
            $zoneRates = [
                'reguler' => ['label' => "Kurir Kebun Reguler (± {$kmFormatted} km • 1-2 Hari)", 'cost' => 8000],
                'instan'  => ['label' => "Kurir Kebun Instan (± {$kmFormatted} km • Hari Ini)", 'cost' => 14000],
            ];
        } elseif ($distanceKm !== null && $distanceKm <= 40.0) {
            $kmFormatted = (string) round($distanceKm);
            $zoneRates = [
                'reguler' => ['label' => "Reguler Antar Wilayah (± {$kmFormatted} km • 1-2 Hari)", 'cost' => 15000],
                'instan'  => ['label' => "Express Sehari Sampai (± {$kmFormatted} km)", 'cost' => 24000],
            ];
        } elseif (
            str_contains($addrLower, 'sumatera utara') ||
            str_contains($addrLower, 'north sumatra') ||
            str_contains($addrLower, 'medan')
        ) {
            $zoneRates = [
                'reguler' => ['label' => 'Reguler Antar Kota (2-3 Hari)', 'cost' => 22000],
                'kargo'   => ['label' => 'Kargo Tanaman & Bibit (2-4 Hari)', 'cost' => 35000],
            ];
        } else {
            $zoneRates = [
                'reguler' => ['label' => 'Reguler Nasional (3-6 Hari)', 'cost' => 38000],
                'kargo'   => ['label' => 'Kargo Nasional (4-7 Hari)', 'cost' => 55000],
            ];
        }

        $selectedRate = $zoneRates[$courier] ?? $zoneRates['reguler'];

        $shippingCost = $selectedRate['cost'];
        $serviceFee = 1000;

        return [
            'shipping_courier'  => $selectedRate['label'],
            'shipping_cost'     => $shippingCost,
            'shipping_discount' => 0,
            'service_fee'       => $serviceFee,
            'grand_total'       => $subtotal + $shippingCost + $serviceFee,
        ];
    }

    private function mapMidtransEnabledPayments(?string $paymentMethod, ?string $provider): ?array
    {
        if ($paymentMethod === 'tunai') {
            return null;
        }

        if ($paymentMethod === 'ewallet') {
            $provLower = strtolower($provider ?? '');
            if (str_contains($provLower, 'gopay')) {
                return ['gopay', 'other_qris'];
            }
            if (str_contains($provLower, 'shopeepay')) {
                return ['shopeepay', 'other_qris'];
            }
            // DANA / OVO lewat QRIS (fallback ke gopay/shopeepay jika other_qris belum aktif di sandbox)
            return ['other_qris', 'gopay', 'shopeepay'];
        }

        $channelMap = [
            'BRI'     => ['bri_va'],
            'BCA'     => ['bca_va'],
            'Mandiri' => ['echannel'],
            // BSI VA sering belum aktif di Midtrans Sandbox, fallback ke bank VA aktif
            'BSI'     => ['bsi_va', 'permata_va', 'bni_va'],
        ];

        return $channelMap[$provider] ?? null;
    }

    public function checkout(Request $request)
    {
        $user = auth()->user();
        $userId = $user->id;

        $cartQuery = Cart::with(['product.shop', 'product.farmer.shop'])->where('user_id', $userId);
        if ($request->boolean('direct_buy') && $request->filled('product_id')) {
            $cartQuery->where('product_id', $request->product_id);
        }
        $carts = $cartQuery->get();

        if ($carts->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Keranjang kosong!'], 400);
        }

        DB::beginTransaction();
        try {
            $subtotal = 0;
            $sellerIds = [];
            $primaryProduct = $carts->first()->product;

            foreach ($carts as $cart) {
                $qty = ($request->boolean('direct_buy') && $request->filled('quantity'))
                    ? (int) $request->quantity
                    : $cart->quantity;

                if ($qty <= 0) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Jumlah produk tidak valid.'], 400);
                }

                if ($cart->product->stock < $qty) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => "Stok {$cart->product->name} tidak mencukupi (tersisa {$cart->product->stock})."
                    ], 400);
                }

                $subtotal += (int) $cart->product->price * $qty;
                $ownerId = $cart->product->farmer_id ?? $cart->product->user_id;
                if ($ownerId && !in_array($ownerId, $sellerIds)) {
                    $sellerIds[] = $ownerId;
                }
            }

            $primarySeller = $primaryProduct->farmer ?? null;
            $primaryShop = $primaryProduct->shop ?? ($primarySeller->shop ?? null);
            $clientDistanceKm = $request->filled('distance_km') ? (float) $request->distance_km : null;

            $fees = $this->calculateShippingAndFees(
                $user,
                $primarySeller,
                $primaryShop,
                $request->shipping_courier,
                (int) $subtotal,
                $clientDistanceKm
            );

            $effectiveShippingCost = $request->filled('shipping_cost')
                ? max(0, (int) $request->input('shipping_cost'))
                : (int) $fees['shipping_cost'];
            $effectiveShippingLabel = $request->filled('shipping_courier_label')
                ? (string) $request->input('shipping_courier_label')
                : $fees['shipping_courier'];

            $promo = $this->calculateBuyerPromoDiscount(
                (int) $userId,
                (int) $subtotal,
                (int) $effectiveShippingCost,
                $request->input('shipping_voucher_code'),
                $request->input('discount_voucher_code')
            );

            $promoDiscount = (int) $promo['promo_discount'];
            $effectiveShippingDiscount = min($effectiveShippingCost, (int) $promo['free_shipping_voucher_discount']);

            $netShipping = max(0, $effectiveShippingCost - $effectiveShippingDiscount);
            $serviceFee = (int) $fees['service_fee'];
            $grandTotal = max(0, ($subtotal - $promoDiscount) + $netShipping + $serviceFee);

            $storedProvider = $request->payment_provider;
            if ($request->payment_method === 'tunai') {
                $storedProvider = 'Cash';
            } elseif ($request->payment_method === 'ewallet') {
                $rawProv = trim((string) ($request->payment_provider ?? ''));
                if ($rawProv === '') {
                    $storedProvider = 'QRIS';
                } elseif (str_starts_with(strtoupper($rawProv), 'QRIS')) {
                    $storedProvider = $rawProv;
                } else {
                    $storedProvider = "QRIS ({$rawProv})";
                }
            }

            $orderPayload = [
                'user_id'           => $userId,
                'total_price'       => $grandTotal,
                'status'            => 'pending',
                'payment_method'    => $request->payment_method,
                'payment_provider'  => $storedProvider,
                'shipping_courier'  => $effectiveShippingLabel,
                'shipping_cost'     => $effectiveShippingCost,
                'shipping_discount' => $effectiveShippingDiscount,
                'service_fee'       => $serviceFee,
            ];

            if (Schema::hasColumn('orders', 'promo_discount')) {
                $orderPayload['promo_discount'] = $promoDiscount;
            }
            if (Schema::hasColumn('orders', 'promo_percent')) {
                $orderPayload['promo_percent'] = $promo['promo_percent'];
            }
            if (Schema::hasColumn('orders', 'promo_label')) {
                $orderPayload['promo_label'] = $promo['promo_label'];
            }

            $order = Order::create($orderPayload);

            foreach ($carts as $cart) {
                $qty = ($request->boolean('direct_buy') && $request->filled('quantity'))
                    ? (int) $request->quantity
                    : $cart->quantity;

                OrderItem::create([
                    'order_id'   => $order->id,
                    'product_id' => $cart->product_id,
                    'quantity'   => $qty,
                    'price'      => $cart->product->price
                ]);

                $product = $cart->product;
                $product->stock = max(0, $product->stock - $qty);
                $product->save();
            }

            if ($request->boolean('direct_buy') && $request->filled('product_id')) {
                Cart::where('user_id', $userId)
                    ->where('product_id', $request->product_id)
                    ->delete();
            } else {
                Cart::where('user_id', $userId)->delete();
            }

            Config::$serverKey = env('MIDTRANS_SERVER_KEY');
            Config::$isProduction = env('MIDTRANS_IS_PRODUCTION', false);
            Config::$isSanitized = true;
            Config::$is3ds = true;

            $itemDetails = [];
            foreach ($carts as $cart) {
                $qty = ($request->boolean('direct_buy') && $request->filled('quantity'))
                    ? (int) $request->quantity
                    : $cart->quantity;

                $itemDetails[] = [
                    'id'       => (string) $cart->product_id,
                    'price'    => (int) $cart->product->price,
                    'quantity' => $qty,
                    'name'     => mb_substr($cart->product->name, 0, 50),
                ];
            }

            if ($netShipping > 0) {
                $itemDetails[] = [
                    'id'       => 'SHIPPING',
                    'price'    => (int) $netShipping,
                    'quantity' => 1,
                    'name'     => mb_substr($effectiveShippingLabel, 0, 50),
                ];
            }

            if ($serviceFee > 0) {
                $itemDetails[] = [
                    'id'       => 'SERVICE-FEE',
                    'price'    => (int) $serviceFee,
                    'quantity' => 1,
                    'name'     => 'Biaya Layanan KebunKita',
                ];
            }

            if ($promoDiscount > 0) {
                $itemDetails[] = [
                    'id'       => 'PROMO-DISCOUNT',
                    'price'    => -(int) $promoDiscount,
                    'quantity' => 1,
                    'name'     => mb_substr($promo['discount_voucher_label'] ?? 'Diskon Voucher', 0, 50),
                ];
            }

            $calculatedGrossAmount = array_reduce(
                $itemDetails,
                fn($sum, $item) => $sum + ((int) $item['price'] * (int) $item['quantity']),
                0
            );

            $params = [
                'transaction_details' => [
                    'order_id'     => $order->id . '-' . time(),
                    'gross_amount' => max(1, (int) $calculatedGrossAmount),
                ],
                'item_details' => $itemDetails,
                'customer_details' => [
                    'first_name' => $user->name,
                    'email'      => $user->email,
                    'phone'      => $user->phone,
                ],
                'expiry' => [
                    'start_time' => now()->format('Y-m-d H:i:s O'),
                    'unit'       => 'days',
                    'duration'   => 1,
                ],
                'custom_field1' => 'KebunKita',
            ];

            $enabledPayments = $this->mapMidtransEnabledPayments(
                $request->payment_method,
                $storedProvider
            );

            if ($enabledPayments) {
                $params['enabled_payments'] = $enabledPayments;
            }

            $snapToken = null;
            if ($request->payment_method !== 'tunai') {
                $snapToken = Snap::getSnapToken($params);
            }

            DB::commit();

            $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);
            $buyerName = $user->name;
            foreach ($sellerIds as $sellerId) {
                AppNotification::send(
                    $sellerId,
                    'Pesanan Baru Masuk!',
                    "Pesanan {$invoiceCode} dari {$buyerName} sebesar Rp " . number_format($grandTotal, 0, ',', '.') . " telah dibuat.",
                    'order',
                    '/incoming-orders'
                );
            }

            return response()->json([
                'success'        => true,
                'message'        => $promo['promo_label']
                    ? "Checkout berhasil dengan {$promo['promo_label']}!"
                    : 'Checkout berhasil!',
                'order_id'       => $order->id,
                'snap_token'     => $snapToken,
                'promo_discount' => $promoDiscount,
                'promo_label'    => $promo['promo_label'],
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Gagal checkout: ' . $e->getMessage()], 500);
        }
    }

    public function incomingOrders()
    {
        $sellerId = auth()->id();

        $orders = Order::with(['items.product', 'user', 'dispute'])
            ->whereHas('items.product', function ($query) use ($sellerId) {
                $query->where('farmer_id', $sellerId);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $orders,
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status'         => 'required|string|in:pending,dibayar,dikirim,selesai',
            'delivery_proof' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:3072',
            'delivery_note'  => 'nullable|string|max:255',
        ]);

        $order = Order::with('items.product')->find($id);

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Pesanan tidak ditemukan'], 404);
        }

        $order->status = $request->status;

        if ($request->hasFile('delivery_proof')) {
            if ($order->delivery_proof && Storage::disk('public')->exists($order->delivery_proof)) {
                Storage::disk('public')->delete($order->delivery_proof);
            }
            $path = $request->file('delivery_proof')->store('delivery-proofs', 'public');
            $order->delivery_proof = $path;
        }

        if ($request->filled('delivery_note')) {
            $order->delivery_note = $request->delivery_note;
        }

        if ($request->status === 'selesai' && !$order->received_at) {
            $order->received_at = now();
        }

        $order->save();

        $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);

        $statusMsg = match ($request->status) {
            'dibayar' => "Pembayaran {$invoiceCode} diterima! Penjual sedang menyiapkan pesanan tanamanmu.",
            'dikirim' => "Pesanan {$invoiceCode} sedang dalam perjalanan menuju alamatmu.",
            'selesai' => "Pesanan {$invoiceCode} selesai! Yuk beri ulasan pada tanaman yang kamu beli.",
            default   => "Status pesanan {$invoiceCode} diperbarui menjadi {$request->status}.",
        };

        AppNotification::send(
            $order->user_id,
            "Update Pesanan {$invoiceCode}",
            $statusMsg,
            'order',
            '/my-orders'
        );

        if ($request->status === 'selesai') {
            $sellerIds = $order->items
                ->map(fn($item) => $item->product->farmer_id ?? $item->product->user_id ?? null)
                ->filter()
                ->unique();

            $sellerMsg = $order->delivery_proof
                ? "Pembeli telah mengonfirmasi pesanan {$invoiceCode} selesai & melampirkan foto bukti penerimaan."
                : "Pembeli telah mengonfirmasi penerimaan pesanan {$invoiceCode}.";

            foreach ($sellerIds as $sellerId) {
                AppNotification::send(
                    $sellerId,
                    "Pesanan {$invoiceCode} Selesai",
                    $sellerMsg,
                    'order',
                    '/incoming-orders'
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Status berhasil diubah!',
            'data'    => $order,
        ]);
    }

    public function farmerStats()
    {
        $farmerId = auth()->id();
        $myProductIds = \App\Models\Product::where('farmer_id', $farmerId)->pluck('id');

        $totalOrders = OrderItem::whereIn('product_id', $myProductIds)
            ->distinct('order_id')
            ->count('order_id');

        $totalRevenue = OrderItem::whereIn('product_id', $myProductIds)
            ->whereHas('order', function ($query) {
                $query->whereIn('status', ['dibayar', 'dikirim', 'selesai']);
            })
            ->sum(DB::raw('price * quantity'));

        $topProducts = OrderItem::whereIn('product_id', $myProductIds)
            ->select('product_id', DB::raw('SUM(quantity) as total_sold'))
            ->groupBy('product_id')
            ->orderByDesc('total_sold')
            ->limit(3)
            ->with('product')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'total_orders'  => $totalOrders,
                'total_revenue' => $totalRevenue ?: 0,
                'top_products'  => $topProducts,
            ],
        ]);
    }

    public function show($id)
    {
        $order = Order::with(['items.product.shop', 'items.product.farmer.shop', 'user'])
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Nota tidak ditemukan atau Anda tidak memiliki akses.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $order,
        ]);
    }

    public function callback(Request $request)
    {
        $serverKey = env('MIDTRANS_SERVER_KEY');
        $hashed = hash("sha512", $request->order_id . $request->status_code . $request->gross_amount . $serverKey);

        if ($hashed == $request->signature_key) {
            if ($request->transaction_status == 'capture' || $request->transaction_status == 'settlement') {
                $realOrderId = explode('-', $request->order_id)[0];

                $order = Order::find($realOrderId);
                if ($order) {
                    $order->status = 'dibayar';
                    $order->save();

                    $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);
                    AppNotification::send(
                        $order->user_id,
                        "Pembayaran {$invoiceCode} Berhasil",
                        "Pembayaran telah dikonfirmasi sistem. Pesananmu segera diproses penjual.",
                        'order',
                        '/my-orders'
                    );
                }
            }
        }

        return response()->json(['message' => 'Callback diterima!']);
    }

    public function myOrders()
    {
        $userId = auth()->id();

        $orders = Order::where('user_id', $userId)
            ->with(['items.product.shop', 'items.product.farmer.shop'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $orders,
        ]);
    }

    public function farmerAnalytics()
    {
        $totalRevenue = Order::whereIn('status', ['dibayar', 'dikirim', 'selesai'])->sum('total_price');
        $totalOrders = Order::whereIn('status', ['dibayar', 'dikirim', 'selesai'])->count();
        $pendingOrders = Order::where('status', 'pending')->count();
        $recentOrders = Order::with('user')
            ->orderBy('created_at', 'desc')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'total_revenue'  => $totalRevenue,
                'total_orders'   => $totalOrders,
                'pending_orders' => $pendingOrders,
                'recent_orders'  => $recentOrders,
            ],
        ]);
    }

    public function retryPayment($id)
    {
        $user = auth()->user();
        $order = Order::with(['items.product', 'user'])
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan tidak ditemukan.',
            ], 404);
        }

        if ($order->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan ini sudah dibayar atau diproses.',
            ], 400);
        }

        if ($order->payment_method === 'tunai') {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan COD dibayar tunai saat kurir tiba.',
            ], 400);
        }

        $deadline = $order->created_at->copy()->addDay();
        $remainingMinutes = now()->diffInMinutes($deadline, false);

        if ($remainingMinutes <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Batas waktu pembayaran 1 hari telah berakhir.',
            ], 400);
        }

        try {
            Config::$serverKey = env('MIDTRANS_SERVER_KEY');
            Config::$isProduction = env('MIDTRANS_IS_PRODUCTION', false);
            Config::$isSanitized = true;
            Config::$is3ds = true;

            $itemDetails = [];
            foreach ($order->items as $item) {
                $itemDetails[] = [
                    'id'       => (string) $item->product_id,
                    'price'    => (int) $item->price,
                    'quantity' => (int) $item->quantity,
                    'name'     => mb_substr($item->product->name ?? 'Tanaman KebunKita', 0, 50),
                ];
            }

            $netShipping = max(0, (int) ($order->shipping_cost ?? 0) - (int) ($order->shipping_discount ?? 0));
            if ($netShipping > 0) {
                $itemDetails[] = [
                    'id'       => 'SHIPPING',
                    'price'    => $netShipping,
                    'quantity' => 1,
                    'name'     => mb_substr($order->shipping_courier ?? 'Ongkos Kirim', 0, 50),
                ];
            }

            if ((int) ($order->service_fee ?? 0) > 0) {
                $itemDetails[] = [
                    'id'       => 'SERVICE-FEE',
                    'price'    => (int) $order->service_fee,
                    'quantity' => 1,
                    'name'     => 'Biaya Layanan KebunKita',
                ];
            }

            $promoDiscount = (int) ($order->promo_discount ?? 0);
            if ($promoDiscount > 0) {
                $itemDetails[] = [
                    'id'       => 'PROMO-DISCOUNT',
                    'price'    => -$promoDiscount,
                    'quantity' => 1,
                    'name'     => mb_substr($order->promo_label ?? 'Diskon Pembeli', 0, 50),
                ];
            }

            $calculatedGrossAmount = array_reduce(
                $itemDetails,
                fn($sum, $item) => $sum + ((int) $item['price'] * (int) $item['quantity']),
                0
            );

            $params = [
                'transaction_details' => [
                    'order_id'     => $order->id . '-' . time(),
                    'gross_amount' => max(1, (int) $calculatedGrossAmount),
                ],
                'item_details' => $itemDetails,
                'customer_details' => [
                    'first_name' => $user->name,
                    'email'      => $user->email,
                    'phone'      => $user->phone,
                ],
                'expiry' => [
                    'start_time' => now()->format('Y-m-d H:i:s O'),
                    'unit'       => 'minutes',
                    'duration'   => max(1, (int) $remainingMinutes),
                ],
                'custom_field1' => 'KebunKita',
            ];

            $enabledPayments = $this->mapMidtransEnabledPayments(
                $order->payment_method,
                $order->payment_provider
            );

            if ($enabledPayments) {
                $params['enabled_payments'] = $enabledPayments;
            }

            $snapToken = Snap::getSnapToken($params);

            return response()->json([
                'success'    => true,
                'snap_token' => $snapToken,
                'order_id'   => $order->id,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuka pembayaran: ' . $e->getMessage(),
            ], 500);
        }
    }
}