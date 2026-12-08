<?php

namespace App\Services\PaymentGateway;

use App\Models\InventoryReservation;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\InventoryReservationService;
use App\Services\ProformaInvoiceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class AxisPgPaymentLifecycle
{
    public function __construct(private AxisPgService $gateway) {}

    public function register(Order $order): void
    {
        if ($order->payment_gateway !== 'axispg') { throw new RuntimeException('Not an Axis order.'); }
        DB::table('axispg_payment_checks')->insertOrIgnore([
            'order_id' => $order->id, 'user_id' => $order->user_id, 'auto_fulfill' => true, 'state' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function inspect(Order $order): array
    {
        if ($order->payment_gateway !== 'axispg') { throw new RuntimeException('Not an Axis order.'); }
        $result = AxisPgStatus::parse($this->gateway->fetchTransactionStatus($order->order_reference),
            $order->order_reference, (string) config('services.axispg.merchant_id'), $this->paise($order), (string) $order->id);
        return ['order_id' => $order->id, 'order_reference' => $order->order_reference] + $result;
    }

    private function paise(Order $order): int { return (int) round((float) $order->total_payable * 100); }

    /** Historical fulfillment requires an explicit targeted operator apply; closed orders never reopen automatically. */
    public function sync(Order $order, bool $approveHistorical = false): array
    {
        if ($order->payment_gateway !== 'axispg') { throw new RuntimeException('Not an Axis order.'); }
        $lock = Cache::lock('axispg:sync:' . $order->id, 180);
        if (!$lock->get()) { throw new RuntimeException('Axis payment verification already running.'); }
        try {
            DB::table('axispg_payment_checks')->insertOrIgnore([
                'order_id' => $order->id, 'user_id' => $order->user_id, 'auto_fulfill' => false, 'state' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('axispg_payment_checks')->where('order_id', $order->id)->update(['last_checked_at' => now(), 'updated_at' => now()]);
            // Gateway request happens before database locks. No payment mutation on transport failure.
            $verified = $this->inspect($order);
            $attemptId = DB::transaction(function () use ($order, $verified, $approveHistorical) {
                $o = Order::withTrashed()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($o->payment_gateway !== 'axispg') { throw new RuntimeException('Order gateway changed.'); }
                $check = DB::table('axispg_payment_checks')->where('order_id', $o->id)->lockForUpdate()->first();
                $state = $verified['state'];
                $id = $verified['transaction_id'];
                $writeCheck = fn ($state) => DB::table('axispg_payment_checks')->where('order_id', $o->id)->update([
                    'state' => $state, 'status_code' => $verified['status_code'], 'updated_at' => now(),
                ]);
                $existingCapture = DB::table('axispg_payment_attempts')->where('order_id', $o->id)
                    ->where('gateway_status', 'captured')->lockForUpdate()->get();
                if (!in_array($state, ['captured', 'amount_mismatch', 'failed'], true)) {
                    if ($existingCapture->isEmpty() && !in_array($check->state, ['review', 'fulfilled'], true)) { $writeCheck($state); }
                    return null;
                }
                $attempt = DB::table('axispg_payment_attempts')->where('gateway_transaction_id', $id)->lockForUpdate()->first();
                if ($attempt && (int) $attempt->order_id !== (int) $o->id) {
                    $writeCheck('review');
                    Log::error('AxisPG transaction already mapped to another order', ['order_id' => $o->id]);
                    return null;
                }
                if ($state === 'failed' && (!$existingCapture->isEmpty() || ($attempt && $attempt->gateway_status === 'captured'))) { return null; }
                if ($attempt && $attempt->gateway_status === 'captured'
                    && (int) $attempt->amount_paise !== $verified['amount_paise']) {
                    $writeCheck('review');
                    return null;
                }
                $resolution = $state === 'failed' ? 'failed' : 'captured';
                if ($attempt && $attempt->gateway_status === 'captured' && $attempt->resolution === 'fulfilled') {
                    // Never undo an already fulfilled capture, even after a stale status response.
                    $writeCheck('fulfilled');
                    return null;
                }
                $values = [
                    'order_id' => $o->id, 'gateway_status' => $state === 'failed' ? 'failed' : 'captured',
                    'status_code' => $verified['status_code'], 'amount_paise' => $verified['amount_paise'],
                    'currency' => 'INR', 'resolution' => $resolution, 'review_reason' => null, 'updated_at' => now(),
                ];
                if ($attempt) {
                    DB::table('axispg_payment_attempts')->where('id', $attempt->id)->update($values);
                    $aid = $attempt->id;
                } else {
                    $aid = DB::table('axispg_payment_attempts')->insertGetId($values + ['gateway_transaction_id' => $id, 'created_at' => now()]);
                }
                $review = function (string $reason, string $resolution = 'review') use ($aid, $writeCheck) {
                    $this->resolve($aid, $resolution, $reason);
                    $writeCheck('review');
                    return null;
                };
                $mappedElsewhere = Order::withTrashed()->where('gateway_transaction_id', $id)->where('id', '!=', $o->id)->exists();
                if ($mappedElsewhere) { return $review('Transaction ID already used by another order'); }
                if ($state === 'failed') {
                    if (!$o->trashed() && !$o->confirmed_at && (float) $o->amount_paid === 0.0
                        && in_array($o->status, ['pending', 'payment_failed', 'failed'], true)) {
                        $update = ['status' => 'payment_failed'];
                        if (!$o->gateway_transaction_id) { $update['gateway_transaction_id'] = $id; }
                        $o->update($update);
                        $o->lines()->whereIn('delivery_status', ['pending', 'payment_failed'])->update(['delivery_status' => 'payment_failed']);
                    }
                    $writeCheck('failed');
                    return null;
                }
                if ($state === 'amount_mismatch' || $this->paise($o) !== $verified['amount_paise']) { return $review('Captured amount differs from current order amount'); }
                if ($existingCapture->contains(fn ($a) => $a->gateway_transaction_id !== $id)) { return $review('Multiple captured transactions; finance review', 'duplicate'); }
                if ($o->trashed() || $o->cancelled_at || $o->refunded_at || in_array($o->status, ['cancelled', 'refunded', 'returned', 'cancel_pending'], true)) {
                    return $review('Payment received for a closed order; do not restore automatically');
                }
                if ($o->confirmed_at || $o->status === 'confirmed') {
                    if ((int) round((float) $o->amount_paid * 100) !== $verified['amount_paise'] || ($o->gateway_transaction_id && $o->gateway_transaction_id !== $id)) {
                        return $review('Confirmed order has conflicting payment details');
                    }
                    if (!$o->gateway_transaction_id) { $o->update(['gateway_transaction_id' => $id]); }
                    $this->resolve($aid, 'fulfilled');
                    $writeCheck('fulfilled');
                    return null;
                }
                if (!in_array($o->status, ['pending', 'failed', 'payment_failed'], true)) { return $review('Order status not eligible for automatic fulfillment'); }
                if ((float) $o->amount_paid > 0 && $o->gateway_transaction_id !== $id) { return $review('Order already records another payment'); }
                // Record actual money before inventory fulfillment. Preserve an old failed attempt in the ledger.
                $o->update(['gateway_transaction_id' => $id, 'amount_paid' => $verified['amount_paise'] / 100]);
                if (!$check->auto_fulfill && !$approveHistorical) { return $review('Historical capture requires targeted operator approval'); }
                if (DB::table('refunds')->where('order_id', $o->id)->exists() || DB::table('returns')->where('order_id', $o->id)->exists()) { return $review('Existing refund or return requires finance review'); }
                // Same customer's equal-value paid order may be a duplicate checkout. Conservative hold only Axis order.
                if (Order::where('user_id', $o->user_id)->where('id', '!=', $o->id)->where('total_payable', $o->total_payable)
                    ->where('amount_paid', '>', 0)->whereBetween('created_at', [$o->created_at->copy()->subMinutes(30), $o->created_at->copy()->addMinutes(30)])->exists()) {
                    return $review('Another nearby paid order of the same value; check for duplicate purchase');
                }
                $writeCheck('captured');
                return $aid;
            });
            if ($attemptId) { $this->fulfill($order->id, $attemptId); }
            return $this->summary($order->fresh() ?? $order, $verified);
        } finally { $lock->release(); }
    }

    private function resolve(int $id, string $resolution, ?string $reason = null): void
    {
        DB::table('axispg_payment_attempts')->where('id', $id)->update([
            'resolution' => $resolution, 'review_reason' => $reason, 'updated_at' => now(),
        ]);
    }

    private function fulfill(int $orderId, int $attemptId): void
    {
        try {
            DB::transaction(function () use ($orderId, $attemptId) {
                $o = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                $a = DB::table('axispg_payment_attempts')->where('id', $attemptId)->lockForUpdate()->first();
                if (!$a || $a->resolution !== 'captured' || $a->gateway_status !== 'captured' || $o->payment_gateway !== 'axispg'
                    || !in_array($o->status, ['pending', 'failed', 'payment_failed'], true) || $o->confirmed_at || $o->cancelled_at
                    || $o->refunded_at || $o->gateway_transaction_id !== $a->gateway_transaction_id
                    || $this->paise($o) !== (int) $a->amount_paise || (int) round((float) $o->amount_paid * 100) !== (int) $a->amount_paise) {
                    throw new RuntimeException('Axis order or payment changed before fulfillment.');
                }
                if (DB::table('refunds')->where('order_id', $o->id)->exists() || DB::table('returns')->where('order_id', $o->id)->exists()) {
                    throw new RuntimeException('Refund or return exists.');
                }
                $this->ensureReservations($o);
                app(CheckoutService::class)->confirmOrder($o->order_reference, [
                    'gateway' => 'axispg', 'transaction_id' => $a->gateway_transaction_id,
                    'amount' => $a->amount_paise / 100, 'method' => 'axispg', 'status' => 'paid', 'verified_axis_capture' => true,
                ]);
                $o->refresh();
                if ($o->status !== 'confirmed' || !$o->confirmed_at || $o->gateway_transaction_id !== $a->gateway_transaction_id
                    || $o->lines()->where('delivery_status', '!=', 'confirmed')->exists()) { throw new RuntimeException('Axis order confirmation incomplete.'); }
                $this->resolve($attemptId, 'fulfilled');
                DB::table('axispg_payment_checks')->where('order_id', $orderId)->update(['state' => 'fulfilled', 'updated_at' => now()]);
                if ($o->user?->account_type === 'distributor') {
                    DB::table('axispg_payment_attempts')->where('id', $attemptId)->update(['invoice_pending' => true]);
                }
            });
        } catch (Throwable $e) {
            // Keep verified receipt; no automatic refund or second charge.
            DB::table('axispg_payment_attempts')->where('id', $attemptId)->where('resolution', 'captured')->update([
                'review_reason' => 'Fulfillment incomplete; inspect logs', 'updated_at' => now(),
            ]);
            Log::error('AxisPG capture recorded; fulfillment incomplete', ['order_id' => $orderId, 'error' => $e->getMessage()]);
        }
        $this->processInvoice($attemptId);
    }

    private function ensureReservations(Order $o): void
    {
        $lines = $o->lines()->lockForUpdate()->get();
        if ($lines->isEmpty() || $lines->contains(fn ($l) => !in_array($l->delivery_status, ['pending', 'payment_failed', 'failed'], true)
            || $l->cancelled_at || $l->cancellation_requested_at)) { throw new RuntimeException('Axis order lines require manual review.'); }
        $active = InventoryReservation::where('order_id', $o->id)->whereIn('status', ['held', 'consumed'])->lockForUpdate()->get();
        // Do not automatically reuse consumed inventory for an unconfirmed legacy order.
        if ($active->contains(fn ($r) => $r->status === 'consumed')) { throw new RuntimeException('Consumed stock requires manual review.'); }
        $expected = $lines->groupBy(fn ($l) => $l->product_id . '|' . $l->item_reference_id)->map(fn ($g) => (int) $g->sum('quantity'))->sortKeys()->all();
        $actual = $active->groupBy(fn ($r) => $r->product_id . '|' . $r->item_reference_id)->map(fn ($g) => (int) $g->sum('quantity'))->sortKeys()->all();
        $minutes = (int) config('services.axispg.reservation_minutes', 15);
        if ($expected === $actual && $active->every(fn ($r) => $r->expires_at && $r->expires_at->isFuture())) {
            $expiry = now()->addMinutes($minutes);
            InventoryReservation::whereIn('id', $active->pluck('id'))->update(['expires_at' => $expiry]);
            $o->update(['reservation_expires_at' => $expiry]);
            return;
        }
        $service = app(InventoryReservationService::class);
        $service->releaseForOrder($o->id);
        $items = $lines->sortBy('product_id')->map(fn ($l) => ['product_id' => $l->product_id, 'variant_id' => $l->variant_id,
            'quantity' => (int) $l->quantity, 'item_reference_id' => $l->item_reference_id])->values()->all();
        $r = $service->reserve($o->id, $items, $minutes);
        $o->update(['reservation_token' => $r['token'], 'reservation_expires_at' => $r['expires_at']]);
    }

    public function processInvoice(int $attemptId): void
    {
        try {
            $candidate = DB::table('axispg_payment_attempts')->where('id', $attemptId)->where('invoice_pending', true)->first();
            if (!$candidate) { return; }
            DB::transaction(function () use ($candidate, $attemptId) {
                $o = Order::whereKey($candidate->order_id)->lockForUpdate()->firstOrFail();
                $a = DB::table('axispg_payment_attempts')->where('id', $attemptId)->lockForUpdate()->first();
                if (!$a || !$a->invoice_pending) { return; }
                if (!$o->confirmed_at || $o->payment_gateway !== 'axispg' || $a->resolution !== 'fulfilled') { throw new RuntimeException('Axis invoice requires fulfilled order.'); }
                if (!app(ProformaInvoiceService::class)->generateForOrder($o)) { throw new RuntimeException('Axis invoice missing.'); }
                DB::table('axispg_payment_attempts')->where('id', $attemptId)->update(['invoice_pending' => false, 'updated_at' => now()]);
            });
        } catch (Throwable $e) {
            Log::error('AxisPG invoice retry needed', ['attempt_id' => $attemptId, 'error' => $e->getMessage()]);
        }
    }

    private function summary(Order $o, array $verified): array
    {
        $check = DB::table('axispg_payment_checks')->where('order_id', $o->id)->first();
        return $verified + ['order_status' => $o->status, 'amount_paid' => (float) $o->amount_paid,
            'resolution' => $check->state ?? 'unknown', 'can_retry' => false];
    }
}
