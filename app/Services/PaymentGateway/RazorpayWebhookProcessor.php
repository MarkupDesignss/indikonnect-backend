<?php

namespace App\Services\PaymentGateway;

use App\Models\Refund;
use App\Models\OrderReturn;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RazorpayWebhookProcessor
{
    public function __construct(private RazorpayPaymentLifecycle $lifecycle, private RazorpayService $gateway) {}

    public function process(int $eventId): void
    {
        $event = DB::table('razorpay_webhook_events')->where('id', $eventId)->first();
        if (!$event || $event->processed_at) { return; }
        DB::table('razorpay_webhook_events')->where('id', $eventId)->update(['last_attempt_at' => now(), 'updated_at' => now()]);
        if (str_starts_with($event->event_type, 'refund.')) {
            $this->syncRefund($event->refund_id);
        } else {
            $id = $event->gateway_order_id;
            if (!$id && $event->gateway_payment_id) {
                $payment = $this->gateway->fetchGatewayPayment($event->gateway_payment_id);
                $id = $payment['order_id'] ?? null;
            }
            if (!$id) { throw new RuntimeException('Unable to determine gateway order ID'); }
            $this->lifecycle->synchronizeGatewayOrder($id, $event->gateway_payment_id);
        }
        DB::table('razorpay_webhook_events')->where('id', $eventId)->update(['processed_at' => now(), 'updated_at' => now()]);
    }

    private function syncRefund(string $id): void
    {
        if (!preg_match('/^rfnd_[A-Za-z0-9]+$/D', $id)) { throw new RuntimeException('Invalid refund ID'); }
        $remote = $this->gateway->checkRefundStatus($id);
        if (($remote['id'] ?? null) !== $id) { throw new RuntimeException('Refund mismatch'); }
        $payment = $this->gateway->fetchGatewayPayment($remote['payment_id']);
        $gatewayOrderId = $payment['order_id'] ?? null;
        if ($gatewayOrderId) { $this->lifecycle->synchronizeGatewayOrder($gatewayOrderId, $remote['payment_id']); }
        $status = match ($remote['status'] ?? '') {
            'processed' => 'completed', 'failed' => 'failed', 'pending', 'processing' => 'initiated',
            default => throw new RuntimeException('Unknown refund status'),
        };
        DB::transaction(function () use ($id, $status) {
            $refunds = Refund::where('gateway_reference', $id)->lockForUpdate()->get();
            $returns = OrderReturn::where('refund_transaction_id', $id)->lockForUpdate()->get();
            foreach ($refunds as $row) {
                if ($row->status !== 'completed') {
                    $row->update(['status' => $status, 'completed_at' => $status === 'completed' ? ($row->completed_at ?? now()) : $row->completed_at]);
                }
            }
            foreach ($returns as $row) {
                if ($row->refund_status !== 'completed') { $row->update(['refund_status' => $status]); }
            }
        });
    }
}
