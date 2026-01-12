<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Product;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Mail\OrderConfirmationMail;

class CheckoutController extends Controller
{
    public function create(Request $request)
    {
        // simple validation
        $items = $request->input('items', []);
        $customer = $request->input('customer', []);
        $shipping = $request->input('shipping', []);
        if (empty($items)) {
            return response()->json(['error'=>'No items'],400);
        }

        $total = 0;
        $orderItems = [];
        $totalQty = 0;
        foreach($items as $it){
            $p = Product::find($it['product_id'] ?? null);
            if (!$p) continue;
            $qty = max(1, (int)($it['quantity'] ?? 1));
            $size = isset($it['size']) ? strtoupper(trim($it['size'])) : null;
            $basePrice = (int)$p->price;
            $linePrice = $basePrice;
            $variantData = null;
            if ($size) {
                // attempt to load variant override
                $variant = $p->variants()->where('size',$size)->first();
                if ($variant) {
                    if (!is_null($variant->price)) {
                        $linePrice = (int)$variant->price;
                    }
                    $variantData = [
                        'variant_id' => $variant->id,
                        'variant_price' => $variant->price,
                        'variant_stock' => $variant->stock,
                    ];
                    // Optional stock guard: if variant stock defined and insufficient, cap qty
                    if (!is_null($variant->stock) && $variant->stock < $qty) {
                        $qty = max(0, (int)$variant->stock); // reduce to available
                    }
                }
            }
            if ($qty <= 0) continue; // skip lines with zero after stock adjustment
            $orderItems[] = array_filter([
                'product_id'=>$p->id,
                'name'=>$p->name,
                'price'=>$linePrice,
                'quantity'=>$qty,
                'size'=>$size,
            ]) + ($variantData ?? []);
            $total += $linePrice * $qty;
            $totalQty += $qty;
        }

        // compute shipping cost using RajaOngkir when configured
        $method = strtoupper((string)($shipping['method'] ?? 'REG'));
        $shippingCost = 0;
        $grandTotal = 0;

        $apiKey = config('services.rajaongkir.api_key');
        $baseUrl = rtrim(config('services.rajaongkir.base_url'), '/');
        $origin = config('services.rajaongkir.origin_city_id');
        $defaultWeight = (int)config('services.rajaongkir.default_weight_gram', 500);
        $weight = max(1, $totalQty) * $defaultWeight; // grams

        $destination = $shipping['destination_city_id'] ?? null;
        $courier = strtolower($shipping['courier'] ?? 'jne');
        $selectedService = strtoupper($shipping['service'] ?? 'REG');

        if ($apiKey && $origin && $destination) {
            $endpoint = $baseUrl . '/cost';
            $resp = Http::withHeaders([
                'key' => $apiKey,
                'Content-Type' => 'application/x-www-form-urlencoded'
            ])->asForm()->post($endpoint, [
                'origin' => $origin,
                'destination' => $destination,
                'weight' => $weight,
                'courier' => $courier,
            ]);
            if ($resp->ok()){
                $data = $resp->json();
                $results = $data['rajaongkir']['results'][0]['costs'] ?? [];
                foreach ($results as $c) {
                    $svc = strtoupper($c['service'] ?? '');
                    if ($svc === $selectedService) {
                        $shippingCost = (int)($c['cost'][0]['value'] ?? 0);
                        break;
                    }
                }
            }
        }
        if ($shippingCost <= 0) {
            // fallback estimator when RajaOngkir not configured/unavailable
            $weightKg = max(0.5, $totalQty * 0.5);
            $base = $method === 'EXPRESS' ? 30000 : 15000;
            $perKg = $method === 'EXPRESS' ? 8000 : 5000;
            $shippingCost = $base + (int)ceil($weightKg) * $perKg;
        }

        $grandTotal = $total + $shippingCost;

        $order = Order::create([
            'order_number' => 'HR'.time().Str::random(4),
            'total_amount' => $grandTotal,
            'items' => $orderItems,
            'status' => 'pending',
            'user_id' => optional($request->user())->id,
            'customer_name' => $customer['name'] ?? null,
            'customer_phone' => $customer['phone'] ?? null,
            'shipping_address' => $shipping['address'] ?? null,
            'shipping_city' => $shipping['city'] ?? null,
            'shipping_province' => $shipping['province'] ?? null,
            'shipping_postal_code' => $shipping['postal_code'] ?? null,
            'shipping_method' => $method,
            'shipping_cost' => $shippingCost,
            'courier' => strtoupper($courier),
        ]);

        // create Midtrans snap token (server-side)
        $serverKey = config('services.midtrans.server_key');
        $isProd = config('services.midtrans.is_production');

        $payload = [
            'transaction_details' => [
                'order_id' => $order->order_number,
                'gross_amount' => $grandTotal
            ],
            'item_details' => array_map(function($it){
                return ['id'=>$it['product_id'],'price'=>$it['price'],'quantity'=>$it['quantity'],'name'=>$it['name']];
            }, $orderItems)
        ];

        // add shipping as an item so total matches
        $payload['item_details'][] = [
            'id' => 'SHIPPING',
            'price' => $shippingCost,
            'quantity' => 1,
            'name' => 'Ongkir ('.($shipping['courier'] ?? 'custom').' '.($shipping['service'] ?? $method).')'
        ];

        // call Midtrans Snap API
        $endpoint = $isProd ? 'https://app.midtrans.com/snap/v1/transactions' : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

        $http = Http::withBasicAuth($serverKey, '');
        if (!config('services.midtrans.verify_ssl', true)) {
            // For local development on Windows with missing CA bundle
            $http = $http->withOptions(['verify' => false]);
        }
        $resp = $http->post($endpoint, $payload);

        if ($resp->failed()){
            return response()->json(['error'=>'midtrans error','details'=>$resp->body()],500);
        }

        $body = $resp->json();
        $order->midtrans_token = $body['token'] ?? null;
        $order->midtrans_transaction_id = $body['transaction_id'] ?? null;
        $order->save();

        // Send order confirmation email (best-effort)
        try {
            $recipient = $order->user ? $order->user->email : null;
            if (!$recipient && !empty($customer['email'] ?? '')) {
                $recipient = $customer['email'];
            }
            if ($recipient) {
                $mailable = new OrderConfirmationMail($order);
                Mail::to($recipient)->send($mailable);
                \App\Services\EmailLogger::sent(
                    $recipient,
                    'Konfirmasi Order '.$order->order_number,
                    'emails.order_confirmation',
                    ['order_number' => $order->order_number]
                );
            }
        } catch (\Exception $mailEx) {
            // Silent log to avoid breaking checkout
            Log::warning('Order confirmation mail failed: '.$mailEx->getMessage());
            if (!empty($recipient)) {
                \App\Services\EmailLogger::failed(
                    $recipient,
                    'Konfirmasi Order '.$order->order_number,
                    'emails.order_confirmation',
                    ['order_number' => $order->order_number],
                    $mailEx->getMessage()
                );
            }
        }

        return response()->json(['order'=>$order,'snap_token'=>$order->midtrans_token]);
    }
}
