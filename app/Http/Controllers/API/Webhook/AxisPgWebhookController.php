<?php

namespace App\Http\Controllers\API\Webhook;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\PaymentGateway\AxisPgPaymentLifecycle;
use App\Services\PaymentGateway\AxisPgService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AxisPgWebhookController extends Controller
{
    public function handle(Request $request)
    {
        Log::info('AxisPG webhook received', ['has_enc_data' => $request->filled('encData')]);
        try {
            // Always verify Freecharge JWS and decrypt with the merchant key. The signed
            // callback is a hint; the independent server-to-server status determines payment.
            $payload = app(AxisPgService::class)->decryptResponse($request->all(), false);
        } catch (Throwable $e) {
            Log::warning('AxisPG callback verification failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Invalid AxisPG callback'], 400);
        }
        $nested = $payload['data'] ?? [];
        if (is_string($nested)) { $nested = json_decode($nested, true); }
        $reference = $payload['merchantTxnId'] ?? (is_array($nested) ? ($nested['merchantTxnId'] ?? null) : null);
        if (!is_string($reference) || !preg_match('/^[a-zA-Z0-9_-]{1,30}$/D', $reference)) {
            return response()->json(['success' => false, 'message' => 'Invalid merchant transaction reference'], 400);
        }
        $order = Order::withTrashed()->with('user')->where('order_reference', $reference)->where('payment_gateway', 'axispg')->first();
        if (!$order) { return response()->json(['success' => false, 'message' => 'Axis order not found'], 404); }
        Log::info('AxisPG verified callback', ['order_reference' => $reference, 'status_code' => is_string($payload['statusCode'] ?? null) ? $payload['statusCode'] : null]);
        try {
            $result = app(AxisPgPaymentLifecycle::class)->sync($order);
        } catch (Throwable $e) {
            Log::warning('AxisPG status verification unavailable', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            // Do not show failure/offer repayment merely because status enquiry is unavailable.
            return response()->json(['success' => false, 'message' => 'Payment status verification pending. Do not pay again.'], 503);
        }
        if ($order->trashed()) { return response()->json(['success' => true, 'payment' => $result]); }
        $isDistributor = $order->user?->account_type === 'distributor';
        $base = rtrim($isDistributor ? config('services.frontend.distributor_url', 'https://distributor.indiekonnect.com/')
            : config('services.frontend.customer_url', 'https://indiekonnect.com/'), '/');
        // Keep the existing successful checkout redirect contract. For a pending or failed
        // payment, use the existing checkout route without automatically offering repayment.
        if ($result['resolution'] === 'fulfilled' && $result['order_status'] === 'confirmed') {
            return redirect()->away($base . '/order-confirmation/?' . http_build_query([
                'order_reference' => $reference, 'order_id' => $order->id,
            ]));
        }
        return redirect()->away($base . '/checkout/?' . http_build_query([
            'checkout_type' => $order->checkout_type ?? 'cart', 'address_id' => $order->address_id,
            'order_reference' => $reference, 'gateway' => 'axispg',
            'payment_status' => $result['resolution'] === 'failed' ? 'failed' : 'pending',
            'show_repay' => 'false', 'requires_review' => $result['resolution'] === 'review' ? 'true' : 'false',
        ]));
    }
}
