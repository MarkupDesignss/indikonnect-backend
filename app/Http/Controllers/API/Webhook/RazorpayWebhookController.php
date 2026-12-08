<?php

namespace App\Http\Controllers\API\Webhook;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessRazorpayWebhook;
use App\Services\PaymentGateway\RazorpayService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RazorpayWebhookController extends Controller
{
    public function handle(Request $request, RazorpayService $gateway): JsonResponse
    {
        $raw = $request->getContent();
        if (!$gateway->verifyWebhook($raw, $request->header('X-Razorpay-Signature'))) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $event = $data['event'] ?? '';
            if (!in_array($event, ['payment.authorized', 'payment.captured', 'payment.failed', 'order.paid', 'refund.created', 'refund.processed', 'refund.failed'], true)) {
                return response()->json(['status' => 'ignored']);
            }
            $payment = $data['payload']['payment']['entity'] ?? [];
            $order = $data['payload']['order']['entity'] ?? [];
            $refund = $data['payload']['refund']['entity'] ?? [];
            $orderId = $payment['order_id'] ?? $order['id'] ?? null;
            $paymentId = $payment['id'] ?? $refund['payment_id'] ?? null;
            $refundId = $refund['id'] ?? null;
            if (str_starts_with($event, 'refund.') ? !$refundId : (!$orderId && !$paymentId)) {
                return response()->json(['error' => 'Missing event identifiers'], 400);
            }
            // Do not retain card/contact information or full webhook bodies.
            $key = hash('sha256', $request->header('x-razorpay-event-id') ?: $raw);
            DB::table('razorpay_webhook_events')->insertOrIgnore([
                'event_key' => $key, 'event_type' => $event, 'gateway_order_id' => $orderId,
                'gateway_payment_id' => $paymentId, 'refund_id' => $refundId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $stored = DB::table('razorpay_webhook_events')->where('event_key', $key)->first();
            if (!$stored) { throw new \RuntimeException('Webhook not persisted'); }
            if (!$stored->processed_at) {
                try {
                    // Durable inbox above is the fallback when queue dispatch/worker fails.
                    ProcessRazorpayWebhook::dispatch($stored->id)->onConnection('database')->onQueue('payments');
                } catch (\Throwable $e) {
                    Log::warning('Razorpay webhook queued for scheduled recovery', ['event_id' => $stored->id]);
                }
            }
            return response()->json(['status' => 'accepted']);
        } catch (\JsonException $e) {
            return response()->json(['error' => 'Invalid JSON'], 400);
        } catch (\Throwable $e) {
            Log::error('Razorpay webhook persistence failed', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Temporary processing error'], 503);
        }
    }
}
