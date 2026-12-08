<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\PaymentGateway\RazorpayPaymentLifecycle;
use App\Services\PaymentGateway\RazorpayWebhookProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReconcileRazorpayPayments extends Command
{
    protected $signature = 'razorpay:reconcile {--limit=100} {--reference=} {--legacy : Discover old orders without stored gateway IDs} {--days=30}';
    protected $description = 'Verify Razorpay payments and recover captured but unfulfilled purchases';

    public function handle(RazorpayPaymentLifecycle $lifecycle, RazorpayWebhookProcessor $processor): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $errors = 0;
        $run = function (callable $fn, array $context) use (&$errors) {
            try { $fn(); } catch (\Throwable $e) {
                $errors++;
                Log::error('Razorpay reconciliation failed', $context + ['error' => $e->getMessage()]);
                $this->warn('Reconciliation item failed; see logs.');
            }
        };
        if ($reference = $this->option('reference')) {
            $order = Order::withTrashed()->where('order_reference', $reference)->firstOrFail();
            $run(function () use ($lifecycle, $order) { $this->line(json_encode($lifecycle->syncLocalOrder($order, true), JSON_PRETTY_PRINT)); }, ['order_id' => $order->id]);
            return $errors ? self::FAILURE : self::SUCCESS;
        }
        if ($this->option('legacy')) {
            Order::withTrashed()->where('payment_gateway', 'razorpay')->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
                ->chunkById($limit, function ($orders) use ($run, $lifecycle) {
                    foreach ($orders as $order) { $run(fn () => $lifecycle->syncLocalOrder($order, true), ['order_id' => $order->id]); }
                });
            return $errors ? self::FAILURE : self::SUCCESS;
        }
        // Process the durable inbox even if queue workers are offline.
        $events = DB::table('razorpay_webhook_events')->whereNull('processed_at')
            ->orderBy('last_attempt_at')->orderBy('id')->limit($limit)->get();
        foreach ($events as $event) { $run(fn () => $processor->process($event->id), ['event_id' => $event->id]); }
        // Poll recent sessions (late authorization) and unresolved captures, with fair rotation.
        $sessions = DB::table('razorpay_payment_sessions as s')->where(function ($q) {
            $q->where('s.created_at', '>=', now()->subDays(7))->orWhereExists(function ($sub) {
                $sub->selectRaw('1')->from('razorpay_payment_attempts as a')->whereColumn('a.gateway_order_id', 's.gateway_order_id')->where('a.resolution', 'captured');
            });
        })->orderBy('s.last_checked_at')->orderBy('s.id')->limit($limit)->get();
        foreach ($sessions as $session) {
            // Rotate a failed API request too, so it cannot starve the rest of the queue.
            DB::table('razorpay_payment_sessions')->where('id', $session->id)->update(['last_checked_at' => now()]);
            $run(fn () => $lifecycle->synchronizeGatewayOrder($session->gateway_order_id), ['gateway_order_id' => $session->gateway_order_id]);
        }
        $invoices = DB::table('razorpay_payment_attempts')->where('invoice_pending', true)
            ->orderBy('invoice_last_attempt_at')->orderBy('id')->limit($limit)->get();
        foreach ($invoices as $invoice) {
            DB::table('razorpay_payment_attempts')->where('id', $invoice->id)->update(['invoice_last_attempt_at' => now()]);
            $run(fn () => $lifecycle->processPendingInvoice($invoice->id), ['attempt_id' => $invoice->id]);
        }
        $this->info('Razorpay reconciliation finished. Errors: ' . $errors);
        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
