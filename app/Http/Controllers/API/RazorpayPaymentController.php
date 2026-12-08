<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\PaymentGateway\RazorpayPaymentLifecycle;
use App\Services\PaymentGateway\RazorpayService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RazorpayPaymentController extends Controller
{
    public function verify(Request $request, RazorpayPaymentLifecycle $lifecycle, RazorpayService $gateway): JsonResponse
    {
        $data = $request->validate([
            'order_reference' => ['required', 'string', 'max:100'],
            'razorpay_order_id' => ['required', 'string', 'max:100', 'regex:/^order_[A-Za-z0-9]+$/D'],
            'razorpay_payment_id' => ['required', 'string', 'max:100', 'regex:/^pay_[A-Za-z0-9]+$/D'],
            'razorpay_signature' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
        ]);
        $order = Order::where('order_reference', $data['order_reference'])->where('user_id', $request->user()->id)->where('payment_gateway', 'razorpay')->firstOrFail();
        try {
            $session = DB::table('razorpay_payment_sessions')->where('order_id', $order->id)->where('gateway_order_id', $data['razorpay_order_id'])->first();
            if (!$session) {
                $lifecycle->discover($order);
                $session = DB::table('razorpay_payment_sessions')->where('order_id', $order->id)->where('gateway_order_id', $data['razorpay_order_id'])->first();
            }
            if (!$session || !$gateway->verifyCheckoutSignature($session->gateway_order_id, $data['razorpay_payment_id'], $data['razorpay_signature'])) {
                return response()->json(['success' => false, 'message' => 'Invalid payment signature or order association.'], 422);
            }
            $lifecycle->synchronizeGatewayOrder($session->gateway_order_id, $data['razorpay_payment_id']);
            return response()->json(['success' => true, 'data' => $lifecycle->summary($order->fresh())]);
        } catch (\Throwable $e) {
            return $this->unavailable($order, $e);
        }
    }

    public function status(Request $request, string $orderReference, RazorpayPaymentLifecycle $lifecycle): JsonResponse
    {
        $order = Order::where('order_reference', $orderReference)->where('user_id', $request->user()->id)->where('payment_gateway', 'razorpay')->firstOrFail();
        try {
            return response()->json(['success' => true, 'data' => $lifecycle->syncLocalOrder($order)]);
        } catch (\Throwable $e) {
            return $this->unavailable($order, $e);
        }
    }

    private function unavailable(Order $order, \Throwable $e): JsonResponse
    {
        Log::warning('Razorpay verification temporarily unavailable', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        return response()->json(['success' => false, 'message' => 'Payment verification pending. Do not pay again until status is verified.'], 503);
    }
}
