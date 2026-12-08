<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\PaymentGateway\AxisPgPaymentLifecycle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AxisPgPaymentController extends Controller
{
    public function status(Request $request, string $orderReference, AxisPgPaymentLifecycle $lifecycle)
    {
        $order = Order::where('user_id', $request->user()->id)->where('payment_gateway', 'axispg')
            ->where('order_reference', $orderReference)->firstOrFail();
        try {
            return response()->json(['success' => true, 'data' => $lifecycle->sync($order)]);
        } catch (Throwable $e) {
            Log::warning('AxisPG customer verification pending', ['order_id' => $order->id]);
            return response()->json(['success' => false, 'message' => 'Payment verification pending. Do not pay again.', 'can_retry' => false], 503);
        }
    }
}
