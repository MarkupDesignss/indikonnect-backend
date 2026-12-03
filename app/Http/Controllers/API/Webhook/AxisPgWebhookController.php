<?php

namespace App\Http\Controllers\API\Webhook;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\PaymentGateway\AxisPgService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AxisPgWebhookController extends Controller
{
    protected CheckoutService $checkoutService;

    public function __construct(CheckoutService $checkoutService)
    {
        $this->checkoutService = $checkoutService;
    }

    public function handle(Request $request)
    {
        Log::info('AxisPG webhook received', [
            'fields' => array_keys($request->all()),
            'has_enc_data' => $request->filled('encData'),
        ]);

        try {

            // ==========================================
            // INITIALIZE AXIS PG SERVICE
            // ==========================================

            $axisPgService = new AxisPgService(
                config('services.axispg')
            );

            // ==========================================
            // VERIFY AND DECRYPT CALLBACK
            // ==========================================

            try {

                $payload = $axisPgService->decryptResponse(
                    $request->all()
                );
            } catch (Throwable $e) {

                Log::warning('AxisPG callback verification failed', [
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid AxisPG callback',
                ], 400);
            }

            // ==========================================
            // EXTRACT VERIFIED RESPONSE
            // ==========================================

            $merchantTxnId = $payload['merchantTxnId'] ?? null;
            $statusCode = $payload['statusCode'] ?? null;
            $txnReferenceId = $payload['txnReferenceId'] ?? null;

            $amount = $payload['amount']
                ?? $payload['merchantTxnAmount']
                ?? null;

            if (
                !is_string($merchantTxnId) ||
                trim($merchantTxnId) === '' ||
                str_contains($merchantTxnId, ',') ||
                !is_string($statusCode) ||
                trim($statusCode) === ''
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Missing or invalid callback fields',
                ], 400);
            }

            Log::info('AxisPG verified callback', [
                'merchantTxnId' => $merchantTxnId,
                'statusCode' => $statusCode,
                'txnReferenceId' => $txnReferenceId,
                'amount' => $amount,
            ]);

            // ==========================================
            // PREVENT CONCURRENT WEBHOOK PROCESSING
            // ==========================================

            $lock = Cache::lock(
                'axispg:webhook:' . hash('sha256', $merchantTxnId),
                300
            );

            if (!$lock->get()) {

                return response()->json([
                    'success' => false,
                    'message' => 'Payment is being processed. Please retry.',
                ], 503);
            }

            try {

                // ==========================================
                // FIND ORDER
                // ==========================================

                $order = Order::with('user')
                    ->where('order_reference', $merchantTxnId)
                    ->first();

                if (!$order) {

                    Log::warning('AxisPG webhook: Order not found', [
                        'merchantTxnId' => $merchantTxnId,
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'Order not found',
                    ], 404);
                }

                // ==========================================
                // VALIDATE PAYMENT GATEWAY
                // ==========================================

                if ($order->payment_gateway !== 'axispg') {

                    Log::warning('AxisPG payment gateway mismatch', [
                        'order_reference' => $merchantTxnId,
                        'payment_gateway' => $order->payment_gateway,
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid payment gateway',
                    ], 422);
                }

                // ==========================================
                // FRONTEND REDIRECTION URLS
                // ==========================================

                $isDistributor = $order->user
                    && $order->user->account_type === 'distributor';

                $distributorBase = rtrim(
                    config(
                        'services.frontend.distributor_url',
                        //'https://www.markupdesigns.net/indiekonnect-distributor'
                        'https://distributor.indiekonnect.com/'
                    ),
                    '/'
                );

                $customerBase = rtrim(
                    config(
                        'services.frontend.customer_url',
                        // 'https://www.markupdesigns.net/indiekonnect-web'
                        'https://www.indiekonnect.com/'
                    ),
                    '/'
                );

                // $historyUrl = $isDistributor
                //     ? $distributorBase . '/distributor/order-history/'
                //     : $customerBase . '/profile/?tab=orders';
                $historyUrl = $isDistributor
                    ? $distributorBase . '/order-confirmation/?' . http_build_query([
                        'order_reference' => $order->order_reference,
                        'order_id'        => $order->id,
                    ])
                    : $customerBase . '/order-confirmation/?' . http_build_query([
                        'order_reference' => $order->order_reference,
                        'order_id'        => $order->id,
                    ]);

                $checkoutBase = $isDistributor
                    ? $distributorBase . '/checkout/'
                    : $customerBase . '/checkout/';

                $retryUrl = $checkoutBase . '?' . http_build_query([
                    'checkout_type' => 'cart',
                    'address_id' => $order->address_id,
                    'order_reference' => $merchantTxnId,
                    'gateway' => $order->payment_gateway,
                    'payment_status' => 'pending',
                    'cancelled' => 'true',
                    'show_repay' => 'true',
                ]);

                // ==========================================
                // ALREADY CONFIRMED ORDER
                // ==========================================

                if (
                    $order->confirmed_at ||
                    $order->status === 'confirmed'
                ) {

                    Log::info('AxisPG webhook: Order already confirmed', [
                        'merchantTxnId' => $merchantTxnId,
                        'status' => $order->status,
                    ]);

                    return redirect()->away($historyUrl);
                }

                // ==========================================
                // PAYMENT SUCCESS
                // ==========================================

                if ($statusCode === 'SPG-0000') {

                    // Validate transaction reference
                    if (
                        !is_string($txnReferenceId) ||
                        trim($txnReferenceId) === ''
                    ) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Transaction reference is missing',
                        ], 422);
                    }

                    // Validate payment amount
                    if (
                        !is_numeric($amount) ||
                        !is_finite((float) $amount) ||
                        (float) $amount <= 0
                    ) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Invalid payment amount',
                        ], 422);
                    }

                    $expectedAmount = (int) round(
                        (float) $order->total_payable * 100
                    );

                    $receivedAmount = (int) round(
                        (float) $amount * 100
                    );

                    if ($expectedAmount !== $receivedAmount) {

                        Log::error('AxisPG payment amount mismatch', [
                            'merchantTxnId' => $merchantTxnId,
                            'expected_amount' => $order->total_payable,
                            'received_amount' => $amount,
                        ]);

                        return response()->json([
                            'success' => false,
                            'message' => 'Payment amount mismatch',
                        ], 422);
                    }

                    // Validate currency when provided
                    if (
                        isset($payload['currency']) &&
                        $payload['currency'] !== 'INR'
                    ) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Invalid payment currency',
                        ], 422);
                    }

                    // Only confirm eligible unpaid orders
                    if (!in_array(
                        $order->status,
                        ['pending', 'payment_failed'],
                        true
                    )) {

                        Log::error('AxisPG unexpected order status', [
                            'merchantTxnId' => $merchantTxnId,
                            'status' => $order->status,
                        ]);

                        return response()->json([
                            'success' => false,
                            'message' => 'Order requires payment reconciliation',
                        ], 409);
                    }

                    // Preserve existing checkout confirmation flow
                    $result = $this->checkoutService->confirmOrder(
                        $merchantTxnId,
                        [
                            'gateway' => 'axispg',
                            'transaction_id' => $txnReferenceId,
                            'amount' => $amount,
                        ]
                    );

                    $order->refresh();

                    if (
                        empty($result['success']) ||
                        !$order->confirmed_at
                    ) {

                        Log::error('AxisPG order confirmation failed', [
                            'merchantTxnId' => $merchantTxnId,
                            'order_status' => $order->status,
                        ]);

                        return response()->json([
                            'success' => false,
                            'message' => 'Order confirmation failed',
                        ], 500);
                    }

                    Log::info('AxisPG webhook: Order confirmed', [
                        'merchantTxnId' => $merchantTxnId,
                        'txnReferenceId' => $txnReferenceId,
                    ]);

                    return redirect()->away($historyUrl);
                }

                // ==========================================
                // PAYMENT FAILED / CANCELLED
                // ==========================================

                if (in_array(
                    $statusCode,
                    ['SPG-0001', 'SPG-0003'],
                    true
                )) {

                    Order::where('id', $order->id)
                        ->whereNull('confirmed_at')
                        ->whereIn('status', [
                            'pending',
                            'payment_failed',
                        ])
                        ->update([
                            'status' => 'payment_failed',
                        ]);

                    $order->refresh();

                    Log::info('AxisPG payment failed/cancelled', [
                        'merchantTxnId' => $merchantTxnId,
                        'statusCode' => $statusCode,
                    ]);

                    if ($order->confirmed_at) {
                        return redirect()->away($historyUrl);
                    }

                    if ($order->status !== 'payment_failed') {
                        return redirect()->away($historyUrl);
                    }

                    return redirect()->away($retryUrl);
                }

                // ==========================================
                // PAYMENT PENDING
                // ==========================================

                if ($statusCode === 'SPG-0002') {

                    Log::info('AxisPG payment pending', [
                        'merchantTxnId' => $merchantTxnId,
                    ]);

                    return redirect()->away($historyUrl);
                }

                // ==========================================
                // UNKNOWN PAYMENT STATUS
                // ==========================================

                Log::warning('AxisPG unknown payment status', [
                    'merchantTxnId' => $merchantTxnId,
                    'statusCode' => $statusCode,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Unknown payment status',
                ], 422);
            } finally {

                $lock->release();
            }
        } catch (Throwable $e) {

            Log::error('AxisPG webhook processing error', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Internal Server Error',
            ], 500);
        }
    }
}
