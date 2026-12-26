<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Midtrans\Config;
use Midtrans\Snap;

class OrderController extends Controller
{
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

    private function resolveDeliveryProofUrl(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $baseHost = preg_replace('#/api/?$#', '', $this->courierApiBaseUrl());

        // Jika URL berasal dari backend kurir (trycloudflare lama/aktif atau localhost:8000)
        if (preg_match('#^https?://[^/]+(?:/api)?(/(?:storage|courier-photos|delivery-proofs|proofs)/.+)$#i', $raw, $m)) {
            $path = $m[1];
            if (!str_starts_with($path, '/storage/')) {
                return $baseHost . '/storage' . $path;
            }
            return $baseHost . $path;
        }

        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://')) {
            return $raw;
        }

        $cleanPath = ltrim($raw, '/');
        if (
            str_starts_with($cleanPath, 'delivery-proofs/') ||
            str_starts_with($cleanPath, 'courier-photos/') ||
            str_starts_with($cleanPath, 'proofs/')
        ) {
            return $baseHost . '/storage/' . $cleanPath;
        }

        return $raw;
    }

    private function hydrateOrdersDeliveryProof($orders)
    {
        // Ambil daftar tugas dari backend kurir jika ada order selesai yang belum memiliki delivery_proof
        $missingProofIds = $orders
            ->filter(fn($o) => $o->status === 'selesai' && empty($o->delivery_proof) && !empty($o->courier_id))
            ->pluck('id')
            ->map(fn($id) => (string) $id)
            ->all();

        $remoteDeliveriesByExtId = [];
        if (!empty($missingProofIds)) {
            $secret = $this->courierWebhookSecret();
            $baseUrl = $this->courierApiBaseUrl();
            foreach ([$baseUrl . '/admin/deliveries', $baseUrl . '/deliveries'] as $url) {
                try {
                    $res = Http::connectTimeout(5)
                        ->timeout(10)
                        ->acceptJson()
                        ->withHeaders(['X-Webhook-Secret' => $secret])
                        ->get($url, ['webhook_secret' => $secret]);

                    if ($res->successful()) {
                        $list = $res->json('data') ?? $res->json('deliveries') ?? $res->json();
                        if (is_array($list)) {
                            foreach ($list as $d) {
                                if (!is_array($d)) continue;
                                $extId = (string) ($d['external_order_id'] ?? '');
                                if ($extId !== '') {
                                    $remoteDeliveriesByExtId[$extId] = $d;
                                }
                            }
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        return $orders->map(function ($order) use ($remoteDeliveriesByExtId) {
            $extId = (string) $order->id;
            if (empty($order->delivery_proof) && isset($remoteDeliveriesByExtId[$extId])) {
                $remote = $remoteDeliveriesByExtId[$extId];
                $remotePhoto = $remote['proof_photo_url']
                    ?? $remote['proof_photo']
                    ?? $remote['delivery_proof']
                    ?? $remote['proof_image']
                    ?? $remote['photo_url']
                    ?? null;

                if ($remotePhoto) {
                    $resolved = $this->resolveDeliveryProofUrl($remotePhoto);
                    $order->delivery_proof = $resolved;
                    if (empty($order->delivery_note) && !empty($remote['delivery_note'])) {
                        $order->delivery_note = $remote['delivery_note'];
                    }
                    try {
                        $order->update([
                            'delivery_proof' => $resolved,
                            'delivery_note'  => $order->delivery_note,
                        ]);
                    } catch (\Throwable $e) {
                    }
                }
            } elseif (!empty($order->delivery_proof)) {
                $order->delivery_proof = $this->resolveDeliveryProofUrl($order->delivery_proof);
            }

            return $order;
        });
    }

    public function index()
    {
        $orders = Order::with(['items.product.shop', 'items.product.farmer.shop', 'courier:id,name,phone,avatar'])
            ->where('user_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $this->hydrateOrdersDeliveryProof($orders),
        ]);
    }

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
            return ['other_qris', 'gopay', 'shopeepay'];
        }

        $channelMap = [
            'BRI'     => ['bri_va'],
            'BCA'     => ['bca_va'],
            'Mandiri' => ['echannel'],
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

        $orders = Order::with(['items.product', 'user', 'dispute', 'courier:id,name,phone,avatar'])
            ->whereHas('items.product', function ($query) use ($sellerId) {
                $query->where('farmer_id', $sellerId);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $this->hydrateOrdersDeliveryProof($orders),
        ]);
    }

    /**
     * Ambil daftar user_id kurir yang sedang aktif mengantar pesanan (status = 'dikirim')
     */
    private function getBusyCourierUserIds(?int $excludeOrderId = null): array
    {
        if (! Schema::hasColumn('orders', 'courier_id')) {
            return [];
        }

        $query = Order::where('status', 'dikirim')
            ->whereNotNull('courier_id');

        if ($excludeOrderId) {
            $query->where('id', '!=', $excludeOrderId);
        }

        return $query->pluck('courier_id')
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Sinkronisasi & pengambilan daftar kurir terverifikasi dari KebunKita Kurir Backend
     */
    private function syncAndFetchVerifiedCouriers(?int $excludeOrderId = null): ?array
    {
        $secret = $this->courierWebhookSecret();
        $baseUrl = $this->courierApiBaseUrl();
        $busyUserIds = $this->getBusyCourierUserIds($excludeOrderId);

        $endpoints = [
            $baseUrl . '/couriers/verified',
            $baseUrl . '/admin/couriers',
        ];

        foreach ($endpoints as $url) {
            try {
                $res = Http::connectTimeout(10)
                    ->timeout(25)
                    ->acceptJson()
                    ->withHeaders(['X-Webhook-Secret' => $secret])
                    ->get($url, ['webhook_secret' => $secret]);

                if (! $res->successful()) {
                    continue;
                }

                $rawList = $res->json('data') ?? $res->json('couriers') ?? $res->json();
                if (! is_array($rawList)) {
                    continue;
                }

                $approvedOnly = collect($rawList)->filter(function ($c) {
                    if (! is_array($c)) {
                        return false;
                    }
                    $status = $c['verification_status'] ?? 'approved';
                    return $status === 'approved';
                });

                return $approvedOnly->map(function ($c) use ($busyUserIds) {
                    $email = trim((string) ($c['email'] ?? ''));
                    if ($email === '') {
                        $email = 'kurir-' . ($c['id'] ?? Str::random(6)) . '@kebunkita.local';
                    }

                    $webUser = User::where('email', $email)->first();
                    if (! $webUser) {
                        $payload = [
                            'name'     => $c['name'] ?? 'Mitra Kurir KebunKita',
                            'email'    => $email,
                            'password' => Hash::make(Str::random(24)),
                        ];
                        if (Schema::hasColumn('users', 'role')) {
                            $payload['role'] = 'courier';
                        }
                        if (Schema::hasColumn('users', 'phone') && ! empty($c['phone'])) {
                            $payload['phone'] = $c['phone'];
                        }
                        $webUser = User::create($payload);
                    } else {
                        $updates = [];
                        if (! empty($c['name']) && $webUser->name !== $c['name']) {
                            $updates['name'] = $c['name'];
                        }
                        if (Schema::hasColumn('users', 'phone') && ! empty($c['phone']) && $webUser->phone !== $c['phone']) {
                            $updates['phone'] = $c['phone'];
                        }
                        if (Schema::hasColumn('users', 'role') && ! in_array($webUser->role, ['kurir', 'courier'])) {
                            $updates['role'] = 'courier';
                        }
                        if (! empty($updates)) {
                            $webUser->update($updates);
                        }
                    }

                    $isBusy = in_array((int) $webUser->id, $busyUserIds, true)
                        || (bool) ($c['is_busy'] ?? false)
                        || (($c['duty_status'] ?? '') === 'busy');

                    return [
                        'id'                  => $webUser->id,
                        'user_id'             => $webUser->id,
                        'courier_id'          => $c['id'] ?? $webUser->id,
                        'service_courier_id'  => $c['id'] ?? null,
                        'name'                => $c['name'] ?? $webUser->name,
                        'email'               => $email,
                        'phone'               => $c['phone'] ?? ($webUser->phone ?? '-'),
                        'vehicle_type'        => $c['vehicle_type'] ?? 'Motor Box Tanaman',
                        'plate_number'        => $c['plate_number'] ?? '-',
                        'is_online'           => ! $isBusy,
                        'is_busy'             => $isBusy,
                        'availability_status' => $isBusy ? 'busy' : 'available',
                        'status_label'        => $isBusy ? 'Sedang Bertugas' : 'Online',
                        'verification_status' => 'approved',
                        'avatar'              => $c['photo_url'] ?? $webUser->avatar ?? null,
                    ];
                })->values()->all();
            } catch (\Throwable $e) {
                Log::warning('Gagal mengambil kurir dari ' . $url . ': ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * Daftar kurir yang SUDAH DIVERIFIKASI Admin KebunKita beserta status sibuknya
     */
    public function availableCouriers(Request $request)
    {
        $excludeOrderId = $request->filled('order_id') ? (int) $request->query('order_id') : null;
        $synced = $this->syncAndFetchVerifiedCouriers($excludeOrderId);

        if (is_array($synced)) {
            return response()->json([
                'success' => true,
                'data'    => $synced,
            ]);
        }

        $busyUserIds = $this->getBusyCourierUserIds($excludeOrderId);

        $couriers = User::whereIn('role', ['kurir', 'courier'])
            ->select('id', 'name', 'email', 'phone', 'avatar')
            ->orderBy('name', 'asc')
            ->get()
            ->map(function ($u) use ($busyUserIds) {
                $isBusy = in_array((int) $u->id, $busyUserIds, true);
                return [
                    'id'                  => $u->id,
                    'user_id'             => $u->id,
                    'courier_id'          => $u->id,
                    'name'                => $u->name,
                    'email'               => $u->email,
                    'phone'               => $u->phone ?? '-',
                    'vehicle_type'        => 'Motor Box Tanaman',
                    'plate_number'        => '-',
                    'is_online'           => ! $isBusy,
                    'is_busy'             => $isBusy,
                    'availability_status' => $isBusy ? 'busy' : 'available',
                    'status_label'        => $isBusy ? 'Sedang Bertugas' : 'Online',
                    'avatar'              => $u->avatar,
                ];
            });

        return response()->json([
            'success' => true,
            'data'    => $couriers,
        ]);
    }

    /**
     * Seller memilih kurir terverifikasi & meneruskan pesanan ke aplikasi mobile Kurir
     */
    public function assignCourier(Request $request, $id)
    {
        $request->validate([
            'courier_id'    => 'required',
            'courier_email' => 'nullable|email',
        ]);

        $sellerId = auth()->id();
        $requestedId = $request->input('courier_id');
        $requestedEmail = trim((string) $request->input('courier_email', ''));

        $syncedList = $this->syncAndFetchVerifiedCouriers((int) $id) ?? [];

        $courier = null;

        if ($requestedEmail !== '') {
            $courier = User::where('email', $requestedEmail)->first();
        }

        if (! $courier && ! empty($syncedList)) {
            $matched = collect($syncedList)->first(function ($item) use ($requestedId) {
                return (string) ($item['id'] ?? '') === (string) $requestedId
                    || (string) ($item['service_courier_id'] ?? '') === (string) $requestedId;
            });

            if ($matched && ! empty($matched['email'])) {
                $courier = User::where('email', $matched['email'])->first();
            }
        }

        if (! $courier && is_numeric($requestedId)) {
            $courier = User::where('id', (int) $requestedId)
                ->whereIn('role', ['kurir', 'courier'])
                ->first();
        }

        if (! $courier) {
            return response()->json([
                'success' => false,
                'message' => 'Akun kurir tidak valid atau belum diverifikasi Admin KebunKita.',
            ], 422);
        }

        $activeOtherOrder = Order::where('courier_id', $courier->id)
            ->where('status', 'dikirim')
            ->where('id', '!=', (int) $id)
            ->first();

        if ($activeOtherOrder) {
            $activeInv = 'INV-KK-' . str_pad($activeOtherOrder->id, 4, '0', STR_PAD_LEFT);
            return response()->json([
                'success' => false,
                'message' => "Kurir {$courier->name} sedang bertugas mengantar pesanan {$activeInv}. Tunggu hingga selesai mengantar sebelum menugaskannya kembali.",
            ], 422);
        }

        $order = Order::with(['items.product.shop', 'items.product.farmer.shop', 'user'])
            ->where('id', $id)
            ->whereHas('items.product', function ($query) use ($sellerId) {
                $query->where('farmer_id', $sellerId);
            })
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan tidak ditemukan atau bukan milik tokomu.',
            ], 404);
        }

        $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);
        $buyerName = $order->user?->name ?? 'Pembeli';

        $sellerUser = auth()->user();
        $firstProduct = $order->items->first()?->product;
        $shop = $firstProduct?->shop ?? ($firstProduct?->farmer?->shop ?? ($sellerUser->shop ?? null));

        $itemsSummary = $order->items
            ->map(fn($item) => "{$item->quantity}x " . ($item->product?->name ?? 'Tanaman Hias'))
            ->implode(', ');

        $isCod = ($order->payment_method === 'tunai');

        try {
            $webhookRes = Http::connectTimeout(10)
                ->timeout(25)
                ->acceptJson()
                ->withHeaders([
                    'X-Webhook-Secret' => $this->courierWebhookSecret(),
                ])
                ->post($this->courierApiBaseUrl() . '/webhooks/from-web', [
                    'webhook_secret'    => $this->courierWebhookSecret(),
                    'external_order_id' => (string) $order->id,
                    'courier_email'     => $courier->email,
                    'shop_name'         => $shop?->shop_name ?? $sellerUser->name ?? 'Kebun Seller KebunKita',
                    'pickup_address'    => $shop?->address ?? $sellerUser->address ?? 'Alamat Kebun Penjual',
                    'pickup_phone'      => $shop?->phone ?? $sellerUser->phone ?? '-',
                    'pickup_lat'        => $shop?->latitude ?? $sellerUser->latitude ?? null,
                    'pickup_lng'        => $shop?->longitude ?? $sellerUser->longitude ?? null,
                    'customer_name'     => $buyerName,
                    'dropoff_address'   => $order->user?->address ?? 'Alamat Pembeli',
                    'customer_phone'    => $order->user?->phone ?? '-',
                    'dropoff_lat'       => $order->user?->latitude ?? null,
                    'dropoff_lng'       => $order->user?->longitude ?? null,
                    'items_summary'     => $itemsSummary ?: 'Paket Tanaman KebunKita',
                    'handling_note'     => $isCod
                        ? 'Tagih pembayaran tunai (COD) saat serah terima tanaman.'
                        : 'Pesanan sudah lunas (Non-Tunai). Pastikan pot/tanaman tetap tegak.',
                    'payment_method'    => $isCod ? 'cod' : 'transfer',
                    'cod_amount'        => $isCod ? (float) $order->total_price : 0,
                    'shipping_fee'      => (float) ($order->shipping_cost ?: 15000),
                ]);

            if ($webhookRes->status() === 422 || $webhookRes->status() === 404) {
                return response()->json([
                    'success' => false,
                    'message' => $webhookRes->json('message') ?? 'Kurir belum diverifikasi Admin atau sedang bertugas.',
                ], 422);
            }
        } catch (\Throwable $e) {
            Log::error('Webhook assignCourier gagal: ' . $e->getMessage());
        }

        $order->update([
            'courier_id'          => $courier->id,
            'courier_assigned_at' => now(),
            'status'              => 'dikirim',
        ]);

        AppNotification::send(
            $courier->id,
            "Tugas Pengantaran Baru ({$invoiceCode})",
            "Kamu ditugaskan mengantar pesanan {$invoiceCode} ke {$buyerName}.",
            'order',
            '/courier/orders'
        );

        if ($order->user_id) {
            AppNotification::send(
                $order->user_id,
                "Pesanan {$invoiceCode} Sedang Diantar Kurir",
                "Pesananmu telah diserahkan ke kurir {$courier->name}" . ($courier->phone ? " ({$courier->phone})" : '') . ".",
                'order',
                '/my-orders'
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Pesanan {$invoiceCode} berhasil diteruskan ke kurir {$courier->name}!",
            'data'    => $order->fresh(['items.product', 'user', 'dispute', 'courier:id,name,phone,avatar']),
        ]);
    }

    /**
     * Webhook dari Backend Kurir saat kurir menyelesaikan pengantaran paket
     */
    public function courierCompletedWebhook(Request $request)
    {
        $secret = $this->courierWebhookSecret();
        if ($request->input('webhook_secret') !== $secret && $request->header('X-Webhook-Secret') !== $secret) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $order = Order::with('items.product')->find($request->input('external_order_id'));
        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Order tidak ditemukan'], 404);
        }

        $updatePayload = [
            'status'        => 'selesai',
            'delivery_note' => $request->input('delivery_note') ?: $request->input('notes') ?: 'Paket telah diantar oleh kurir.',
            'received_at'   => now(),
        ];

        $rawProof = $request->input('proof_photo_url')
            ?? $request->input('proof_photo')
            ?? $request->input('delivery_proof')
            ?? $request->input('proof_image')
            ?? $request->input('photo_url')
            ?? null;

        if (!empty($rawProof)) {
            $updatePayload['delivery_proof'] = $this->resolveDeliveryProofUrl((string) $rawProof);
        }

        $order->update($updatePayload);

        $invoiceCode = 'INV-KK-' . str_pad($order->id, 4, '0', STR_PAD_LEFT);
        AppNotification::send(
            $order->user_id,
            "Pesanan {$invoiceCode} Telah Tiba",
            "Kurir telah menyelesaikan pengantaran pesanan {$invoiceCode}. Terima kasih telah berbelanja di KebunKita!",
            'order',
            '/my-orders'
        );

        $sellerIds = $order->items
            ->map(fn($item) => $item->product?->farmer_id ?? $item->product?->user_id ?? null)
            ->filter()
            ->unique();

        foreach ($sellerIds as $sellerId) {
            AppNotification::send(
                $sellerId,
                "Pesanan {$invoiceCode} Selesai Diantar Kurir",
                !empty($updatePayload['delivery_proof'])
                    ? "Kurir telah menyelesaikan pengantaran {$invoiceCode} dan mengunggah foto bukti serah terima."
                    : "Kurir telah menyelesaikan pengantaran pesanan {$invoiceCode}.",
                'order',
                '/incoming-orders'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Status pesanan web diperbarui menjadi selesai dan bukti pengantaran tersimpan.',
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
            if ($order->delivery_proof && Storage::disk('s3')->exists($order->delivery_proof)) {
                Storage::disk('s3')->delete($order->delivery_proof);
            }
            $path = $request->file('delivery_proof')->store('delivery-proofs', 's3');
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
        $order = Order::with(['items.product.shop', 'items.product.farmer.shop', 'user', 'courier:id,name,phone,avatar'])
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
            ->with(['items.product.shop', 'items.product.farmer.shop', 'courier:id,name,phone,avatar'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $this->hydrateOrdersDeliveryProof($orders),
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