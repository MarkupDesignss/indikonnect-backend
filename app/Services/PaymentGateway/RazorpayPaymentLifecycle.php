<?php

namespace App\Services\PaymentGateway;

use App\Models\Order;
use App\Models\InventoryReservation;
use App\Services\CheckoutService;
use App\Services\InventoryReservationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** All amounts are in integer paise. Do not call fulfillment until the capture ledger commits. */
class RazorpayPaymentLifecycle
{
    public function __construct(private RazorpayService $gateway) {}

    private function paise(Order $order): int
    {
        return (int) round((float) $order->total_payable * 100);
    }

    public function registerCreatedOrder(Order $order, array $remote): void
    {
        // The create request uses the local order reference as its receipt.
        if ((int) ($remote['amount'] ?? -1) !== $this->paise($order) || ($remote['currency'] ?? null) !== 'INR') {
            throw new RuntimeException('Created gateway order amount or currency mismatch.');
        }
        $this->registerSession($order, $remote);
    }

    private function registerSession(Order $order, array $remote): void
    {
        $id = $remote['id'] ?? '';
        if (!preg_match('/^order_[A-Za-z0-9]+$/D', $id)
            || ($remote['receipt'] ?? null) !== $order->order_reference
            || !isset($remote['amount'], $remote['currency'])
            || !is_int($remote['amount']) || $remote['amount'] < 0) {
            throw new RuntimeException('Gateway order identity, currency or amount mismatch.');
        }
        DB::table('razorpay_payment_sessions')->insertOrIgnore([
            'order_id' => $order->id, 'gateway_order_id' => $id,
            'amount_paise' => $remote['amount'], 'currency' => substr($remote['currency'], 0, 3),
            'gateway_status' => $remote['status'] ?? 'created',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $stored = DB::table('razorpay_payment_sessions')->where('gateway_order_id', $id)->first();
        if (!$stored || (int) $stored->order_id !== (int) $order->id) {
            throw new RuntimeException('Gateway order mapped to a different local order.');
        }
    }

    /** Recover older sessions by exact server-side receipt, including multiple historical retries. */
    public function discover(Order $order): void
    {
        foreach ($this->gateway->findOrdersByReceipt($order->order_reference) as $remote) {
            $this->registerSession($order, $remote);
        }
    }

    public function synchronizeGatewayOrder(string $gatewayOrderId, ?string $paymentId = null): ?Order
    {
        $remote = $this->gateway->fetchGatewayOrder($gatewayOrderId);
        if (($remote['id'] ?? null) !== $gatewayOrderId) {
            throw new RuntimeException('Unexpected gateway order ID.');
        }
        if (empty($remote['receipt'])) { throw new RuntimeException('Missing gateway order receipt.'); }
        $session = DB::table('razorpay_payment_sessions')->where('gateway_order_id', $gatewayOrderId)->first();
        $order = $session
            ? Order::withTrashed()->find($session->order_id)
            : Order::withTrashed()->where('order_reference', $remote['receipt'] ?? '')->first();
        if (!$order) {
            throw new RuntimeException('No local order for gateway receipt; investigate in dashboard.');
        }
        // Allow legacy cross-gateway purchases to be recorded, but never fulfill them automatically.
        $this->registerSession($order, $remote);
        $payments = $this->gateway->fetchOrderPayments($gatewayOrderId);
        if ($paymentId !== null) {
            $specific = $this->gateway->fetchGatewayPayment($paymentId);
            if (($specific['id'] ?? null) !== $paymentId || ($specific['order_id'] ?? null) !== $gatewayOrderId) {
                throw new RuntimeException('Payment is not associated with this gateway order.');
            }
            $payments = array_values(array_filter($payments, fn ($p) => ($p['id'] ?? null) !== $paymentId));
            $payments[] = $specific;
        }
        // Persist all attempts before trying fulfillment; a delayed failure cannot undo a capture.
        foreach ($payments as $payment) {
            $this->recordAttempt($order, $gatewayOrderId, $payment, $remote);
        }
        DB::table('razorpay_payment_sessions')->where('gateway_order_id', $gatewayOrderId)->update([
            'gateway_status' => $remote['status'] ?? 'unknown', 'last_checked_at' => now(), 'updated_at' => now(),
        ]);
        $this->fulfillRecordedPayment($order->id);
        return $order->fresh();
    }

    private function recordAttempt(Order $order, string $gatewayOrderId, array $payment, array $remote): void
    {
        $id = $payment['id'] ?? '';
        $status = $payment['status'] ?? '';
        if (!preg_match('/^pay_[A-Za-z0-9]+$/D', $id)
            || ($payment['order_id'] ?? null) !== $gatewayOrderId
            || !in_array($status, ['created', 'authorized', 'captured', 'failed', 'refunded'], true)
            || !isset($payment['amount'], $payment['currency'])
            || !is_int($payment['amount']) || $payment['amount'] < 0) {
            throw new RuntimeException('Malformed gateway payment.');
        }
        DB::transaction(function () use ($order, $gatewayOrderId, $payment, $id, $status, $remote) {
            $locked = Order::withTrashed()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $old = DB::table('razorpay_payment_attempts')->where('gateway_payment_id', $id)->lockForUpdate()->first();
            if ($old && ((int) $old->order_id !== (int) $locked->id || $old->gateway_order_id !== $gatewayOrderId)) {
                throw new RuntimeException('Payment ID collision.');
            }
            if ($old && (in_array($old->gateway_status, ['captured', 'refunded'], true)
                && !in_array($status, ['captured', 'refunded'], true)
                || $old->gateway_status === 'refunded' && $status !== 'refunded'
                || $old->gateway_status === 'authorized' && $status === 'created')) {
                return;
            }
            $refunded = max((int) ($old->refunded_paise ?? 0), (int) ($payment['amount_refunded'] ?? 0));
            $valid = $payment['amount'] === $this->paise($locked) && $payment['currency'] === 'INR'
                && $remote['amount'] === $this->paise($locked) && $remote['currency'] === 'INR';
            $resolution = $old->resolution ?? 'pending';
            $reason = $old->review_reason ?? null;
            if (!$valid) {
                $resolution = 'review'; $reason = 'Amount or currency mismatch';
            } elseif ($status === 'refunded' || ($status === 'captured' && $refunded > 0)) {
                if ($resolution !== 'fulfilled') { $resolution = 'review'; $reason = 'Payment has been refunded in whole or part'; }
            } elseif ($status === 'captured') {
                if (!in_array($resolution, ['fulfilled', 'review', 'duplicate'], true)) {
                    $resolution = 'captured'; $reason = null;
                }
            } elseif ($status === 'failed') {
                $resolution = 'failed'; $reason = null;
            } else {
                $resolution = 'pending'; $reason = null;
            }
            $values = [
                'order_id' => $locked->id, 'gateway_order_id' => $gatewayOrderId,
                'amount_paise' => $payment['amount'], 'currency' => substr($payment['currency'], 0, 3),
                'refunded_paise' => $refunded, 'gateway_status' => $status,
                'method' => isset($payment['method']) ? substr((string) $payment['method'], 0, 32) : null,
                'resolution' => $resolution, 'review_reason' => $reason,
                'error_code' => isset($payment['error_code']) ? substr((string) $payment['error_code'], 0, 100) : null,
                'updated_at' => now(),
            ];
            if ($old) {
                DB::table('razorpay_payment_attempts')->where('id', $old->id)->update($values);
            } else {
                DB::table('razorpay_payment_attempts')->insert($values + ['gateway_payment_id' => $id, 'created_at' => now()]);
            }
        });
    }

    /** Full amount captured is durable in the ledger even if any stock or business operation fails. */
    public function fulfillRecordedPayment(int $orderId): void
    {
        // First commit the verified receipt to the local purchase, independent of fulfillment.
        $selected = DB::transaction(function () use ($orderId) {
            $order = Order::withTrashed()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $rows = DB::table('razorpay_payment_attempts')->where('order_id', $orderId)
                ->where('gateway_status', 'captured')->where('refunded_paise', 0)
                ->whereIn('resolution', ['captured', 'fulfilled'])->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) { return null; }
            $existing = (string) $order->gateway_transaction_id;
            $winner = $rows->firstWhere('gateway_payment_id', $existing) ?? $rows->first();
            if ((int) $winner->amount_paise !== $this->paise($order) || $winner->currency !== 'INR') {
                foreach ($rows as $row) { $this->resolve($row->id, 'review', 'Order amount changed after payment'); }
                return null;
            }
            if ($order->trashed() || $order->payment_gateway !== 'razorpay'
                || (!$order->confirmed_at && !in_array($order->status, ['pending', 'failed', 'payment_failed'], true))) {
                foreach ($rows as $row) { if ($row->resolution !== 'fulfilled') { $this->resolve($row->id, 'review', 'Capture received for closed, deleted or different-gateway order'); } }
                return null;
            }
            if ($order->confirmed_at || $order->status === 'confirmed') {
                // Repair missing ID only for an unambiguous already-paid purchase.
                if ($existing === '' && $rows->count() === 1 && $this->paise($order) === (int) round((float) $order->amount_paid * 100)) {
                    $order->update(['gateway_transaction_id' => $winner->gateway_payment_id]);
                    $existing = $winner->gateway_payment_id;
                }
                foreach ($rows as $row) {
                    $this->resolve($row->id, $row->gateway_payment_id === $existing ? 'fulfilled' : 'duplicate', $row->gateway_payment_id === $existing ? null : 'Already confirmed with another or unknown payment');
                }
                return null;
            }
            if ((float) $order->amount_paid > 0 && $existing !== $winner->gateway_payment_id) {
                foreach ($rows as $row) { $this->resolve($row->id, 'review', 'Local order already records a different payment'); }
                return null;
            }
            $order->update(['amount_paid' => $winner->amount_paise / 100, 'gateway_transaction_id' => $winner->gateway_payment_id]);
            foreach ($rows as $row) {
                if ($row->id !== $winner->id) { $this->resolve($row->id, 'duplicate', 'Additional capture; finance must review refund'); }
            }
            return $winner;
        });
        if (!$selected) { return; }
        try {
            DB::transaction(function () use ($orderId, $selected) {
                $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                $attempt = DB::table('razorpay_payment_attempts')->where('id', $selected->id)->lockForUpdate()->first();
                if ($order->confirmed_at || $order->status === 'confirmed') {
                    if ($order->gateway_transaction_id === $selected->gateway_payment_id) { $this->resolve($selected->id, 'fulfilled'); }
                    return;
                }
                if (!$attempt || (int) $attempt->amount_paise !== $this->paise($order) || $attempt->currency !== 'INR' || $attempt->gateway_status !== 'captured' || $attempt->resolution !== 'captured'
                    || (int) $attempt->refunded_paise !== 0 || $order->gateway_transaction_id !== $selected->gateway_payment_id
                    || $order->payment_gateway !== 'razorpay' || !in_array($order->status, ['pending', 'failed', 'payment_failed'], true)) {
                    throw new RuntimeException('Order/payment state changed before fulfillment.');
                }
                $this->ensureReservations($order);
                app(CheckoutService::class)->confirmOrder($order->order_reference, [
                    'gateway' => 'razorpay', 'transaction_id' => $selected->gateway_payment_id,
                    'amount' => $selected->amount_paise / 100, 'method' => $selected->method ?? 'unknown',
                    'status' => 'captured', 'verified_capture' => true,
                ]);
                $this->resolve($selected->id, 'fulfilled');
                if ($order->order_type === 'distributor') {
                    DB::table('razorpay_payment_attempts')->where('id', $selected->id)->update(['invoice_pending' => true]);
                }
            });
        } catch (Throwable $e) {
            Log::error('Razorpay capture recorded; fulfillment needs recovery', ['order_id' => $orderId, 'payment_id' => $selected->gateway_payment_id, 'error' => $e->getMessage()]);
            // Keep 'captured' retryable. Never erase money received or automatically issue a refund.
            DB::table('razorpay_payment_attempts')->where('id', $selected->id)->where('resolution', 'captured')->update(['review_reason' => 'Fulfillment failed; inspect application logs', 'updated_at' => now()]);
        }
    }

    public function processPendingInvoice(int $attemptId): void
    {
        $row = DB::table('razorpay_payment_attempts')->where('id', $attemptId)->first();
        if (!$row || !$row->invoice_pending) { return; }
        DB::transaction(function () use ($row, $attemptId) {
            $order = Order::whereKey($row->order_id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table('razorpay_payment_attempts')->where('id', $attemptId)->lockForUpdate()->first();
            if (!$attempt || !$attempt->invoice_pending) { return; }
            if (!$order->confirmed_at) { throw new RuntimeException('Invoice requires confirmed purchase'); }
            $invoice = app(\App\Services\ProformaInvoiceService::class)->generateForOrder($order);
            if (!$invoice) { throw new RuntimeException('Invoice generation returned no invoice'); }
            DB::table('razorpay_payment_attempts')->where('id', $attemptId)->update(['invoice_pending' => false, 'updated_at' => now()]);
        });
    }

    private function resolve(int $id, string $resolution, ?string $reason = null): void
    {
        DB::table('razorpay_payment_attempts')->where('id', $id)->update(['resolution' => $resolution, 'review_reason' => $reason, 'updated_at' => now()]);
    }

    /** Called under the local order row lock. Replace stale/partial holds as a single transaction. */
    private function ensureReservations(Order $order): void
    {
        $service = app(InventoryReservationService::class);
        $lines = $order->lines()->get();
        if ($lines->isEmpty()) { throw new RuntimeException('Order has no lines.'); }
        $held = InventoryReservation::where('order_id', $order->id)->where('status', 'held')->lockForUpdate()->get();
        if (InventoryReservation::where('order_id', $order->id)->where('status', 'consumed')->exists()) {
            throw new RuntimeException('Unconfirmed order has consumed inventory; manual review required.');
        }
        $expected = $lines->groupBy(fn ($l) => $l->product_id . '|' . $l->item_reference_id)->map(fn ($g) => (int) $g->sum('quantity'))->sortKeys()->all();
        $actual = $held->groupBy(fn ($r) => $r->product_id . '|' . $r->item_reference_id)->map(fn ($g) => (int) $g->sum('quantity'))->sortKeys()->all();
        $minutes = (int) config('services.razorpay.reservation_minutes', 15);
        if ($actual === $expected && $held->every(fn ($r) => $r->expires_at && $r->expires_at->isFuture())) {
            $expiry = now()->addMinutes($minutes);
            InventoryReservation::whereIn('id', $held->pluck('id'))->update(['expires_at' => $expiry]);
            $order->update(['reservation_expires_at' => $expiry]);
            return;
        }
        $service->releaseForOrder($order->id);
        $items = $lines->sortBy('product_id')->map(fn ($line) => [
            'product_id' => $line->product_id, 'variant_id' => $line->variant_id,
            'quantity' => (int) $line->quantity, 'item_reference_id' => $line->item_reference_id,
        ])->values()->all();
        $reservation = $service->reserve($order->id, $items, $minutes);
        $order->update(['reservation_token' => $reservation['token'], 'reservation_expires_at' => $reservation['expires_at']]);
    }

    public function syncLocalOrder(Order $order, bool $discover = false): array
    {
        if ($discover || !DB::table('razorpay_payment_sessions')->where('order_id', $order->id)->exists()) {
            $this->discover($order);
        }
        foreach (DB::table('razorpay_payment_sessions')->where('order_id', $order->id)->pluck('gateway_order_id') as $id) {
            $this->synchronizeGatewayOrder($id);
        }
        return $this->summary($order->fresh());
    }

    public function summary(Order $order): array
    {
        $attempts = DB::table('razorpay_payment_attempts')->where('order_id', $order->id)->get();
        $paid = $attempts->contains(fn ($a) => in_array($a->gateway_status, ['captured', 'refunded'], true));
        $review = $attempts->contains(fn ($a) => in_array($a->resolution, ['review', 'duplicate'], true));
        $inProgress = $attempts->contains(fn ($a) => in_array($a->gateway_status, ['authorized', 'created'], true));
        $sessions = DB::table('razorpay_payment_sessions')->where('order_id', $order->id)->get();
        $gatewayPaid = $sessions->contains(fn ($session) => $session->gateway_status === 'paid');
        $inProgress = $inProgress || ($gatewayPaid && !$paid);
        $status = $paid ? 'captured' : ($inProgress ? 'processing' : ($attempts->isNotEmpty() ? 'failed' : 'pending'));
        if ($paid && !$attempts->contains(fn ($a) => $a->gateway_status === 'captured' && $a->refunded_paise < $a->amount_paise)) { $status = 'refunded'; }
        return [
            'order_id' => $order->id, 'order_reference' => $order->order_reference, 'order_status' => $order->status,
            'payment_status' => $status, 'amount_paid' => (float) $order->amount_paid,
            'fulfillment_status' => $order->confirmed_at || $order->status === 'confirmed' ? 'confirmed' : ($paid ? 'on_hold' : 'pending'),
            'requires_review' => $review || ($paid && !$order->confirmed_at && $order->status !== 'confirmed'),
            'can_retry' => $sessions->count() === 1 && !$paid && !$inProgress && !$review && (float) $order->amount_paid === 0.0
                && !$order->confirmed_at && in_array($order->status, ['pending','failed','payment_failed'], true)
                && $order->created_at && $order->created_at->copy()->addMinutes(30)->isFuture(),
        ];
    }

    public function retry(Order $order): array
    {
        // Discover all old sessions before allowing any retry, and refuse if provider is unavailable.
        $this->syncLocalOrder($order, true);
        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $summary = $this->summary($order);
            $sessions = DB::table('razorpay_payment_sessions')->where('order_id', $order->id)->get();
            $session = $sessions->first();
            if ($order->payment_gateway !== 'razorpay' || !$summary['can_retry'] || $sessions->count() !== 1
                || (int) ($session->amount_paise ?? -1) !== $this->paise($order) || ($session->currency ?? null) !== 'INR'
                || !in_array($session->gateway_status ?? '', ['created', 'attempted'], true)) {
                return ['success' => false, 'message' => 'Payment cannot be retried safely. Check current payment status or contact support.', 'data' => $summary];
            }
            $this->ensureReservations($order);
            $order->update(['status' => 'pending']);
            $order->lines()->update(['delivery_status' => 'pending']);
            return ['success' => true, 'message' => 'Existing payment session resumed.', 'data' => array_merge($summary, [
                'total_items' => $order->lines()->count(), 'total_amount' => (float) $order->total_payable,
                'status' => 'pending', 'order_status' => 'pending', 'payment_status' => 'pending',
                'checkout_type' => $order->checkout_type ?? 'cart', 'gateway' => 'razorpay',
                'razorpay_order_id' => $session->gateway_order_id, 'razorpay_key' => config('services.razorpay.key_id'),
                'payment_expires_at' => $order->created_at->copy()->addMinutes(30)->toDateTimeString(),
                'reservation_expires_at' => $order->reservation_expires_at?->toIso8601String(),
                'reservation_ttl_seconds' => (int) config('services.razorpay.reservation_minutes', 15) * 60,
                'tax_split' => ['delivery_state' => strtolower(optional($order->deliveryAddress)->state ?? ''),
                    'supplier_state' => strtolower(config('app.supplier_state', 'Maharashtra')),
                    'total_cgst' => (float) $order->total_cgst, 'total_sgst' => (float) $order->total_sgst, 'total_igst' => (float) $order->total_igst],
            ])];
        });
    }
}
