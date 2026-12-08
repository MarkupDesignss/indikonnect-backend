<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\PaymentGateway\AxisPgPaymentLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcileAxisPgPayments extends Command
{
    protected $signature = 'axispg:reconcile {--reference=} {--apply : Persist verified result and fulfill eligible orders} {--legacy : Inspect historical Axis orders read-only} {--days=7} {--limit=10}';
    protected $description = 'Check Axis Freecharge transaction status; default is read-only';

    public function handle(AxisPgPaymentLifecycle $lifecycle): int
    {
        $limit = max(1, min(50, (int) $this->option('limit')));
        $days = max(1, min(365, (int) $this->option('days')));
        $apply = (bool) $this->option('apply');
        $ref = $this->option('reference');
        $legacy = (bool) $this->option('legacy');
        if ($legacy && $apply) {
            $this->error('Bulk legacy fulfillment is disabled. Inspect first, then use --reference=... --apply for an approved order.');
            return self::FAILURE;
        }
        $orders = Order::withTrashed()->where('payment_gateway', 'axispg');
        if ($ref) {
            $orders = $orders->where('order_reference', $ref)->get();
            if ($orders->isEmpty()) { $this->error('Axis order not found.'); return self::FAILURE; }
        } elseif ($legacy) {
            $orders = $orders->where('created_at', '>=', now()->subDays($days))
                ->whereIn('status', ['pending', 'failed', 'payment_failed', 'cancelled'])
                ->orderByDesc('id')->limit($limit)->get();
        } else {
            $ids = DB::table('axispg_payment_checks')->where('auto_fulfill', true)
                ->whereNotIn('state', ['fulfilled', 'review'])
                ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays($days))->orWhere('state', 'captured'))
                ->orderBy('last_checked_at')->orderBy('order_id')->limit($limit)->pluck('order_id');
            $indexed = $orders->whereIn('id', $ids)->get()->keyBy('id');
            $orders = $ids->map(fn ($id) => $indexed->get($id))->filter();
        }
        $errors = 0;
        foreach ($orders as $order) {
            try {
                $result = $apply ? $lifecycle->sync($order, (bool) $ref) : $lifecycle->inspect($order);
                $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } catch (Throwable $e) {
                $errors++;
                Log::warning('AxisPG reconciliation failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                $this->warn('Axis order ' . $order->order_reference . ': ' . $e->getMessage());
            }
            usleep(200000);
        }
        if ($apply && !$ref) {
            foreach (DB::table('axispg_payment_attempts')->where('invoice_pending', true)->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
                DB::table('axispg_payment_attempts')->where('id', $id)->update(['updated_at' => now()]);
                $lifecycle->processInvoice((int) $id);
            }
        }
        $this->info('AxisPG ' . ($apply ? 'reconciliation' : 'read-only inspection') . ' finished. Checked: ' . $orders->count() . '; errors: ' . $errors);
        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
