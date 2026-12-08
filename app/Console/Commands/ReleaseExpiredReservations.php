<?php

namespace App\Console\Commands;

use App\Models\InventoryReservation;
use App\Models\Order;
use App\Services\InventoryReservationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReleaseExpiredReservations extends Command
{
    protected $signature = 'reservations:release-expired {--batch=200}';
    protected $description = 'Release expired stock holds without treating Razorpay expiry as a failed payment';

    public function handle(InventoryReservationService $service): int
    {
        $batch = max(1, min(1000, (int) $this->option('batch')));
        $released = 0; $errors = 0;
        InventoryReservation::where('status', 'held')->where('expires_at', '<=', now())
            ->chunkById($batch, function ($rows) use ($service, &$released, &$errors) {
                foreach ($rows as $candidate) {
                    try {
                        $released += DB::transaction(function () use ($candidate, $service) {
                            // Same lock order as payment fulfillment: order first, reservation second.
                            $order = Order::withTrashed()->whereKey($candidate->order_id)->lockForUpdate()->first();
                            $res = InventoryReservation::whereKey($candidate->id)->where('status', 'held')
                                ->where('expires_at', '<=', now())->lockForUpdate()->first();
                            if (!$res) { return 0; }
                            if ($order && ($order->confirmed_at || $order->status === 'confirmed')) {
                                Log::warning('Confirmed order still has held reservation; investigate', ['order_id' => $order->id, 'reservation_id' => $res->id]);
                                return 0;
                            }
                            $service->release($res);
                            if ($order && !in_array($order->payment_gateway, ['razorpay', 'axispg', 'hdfc_sg', 'hdfc_ie'], true)
                                && (float) $order->amount_paid === 0.0
                                && in_array($order->status, ['pending', 'initiated', 'payment_pending'], true)
                                && !InventoryReservation::where('order_id', $order->id)->where('status', 'held')->exists()) {
                                $order->update(['status' => 'payment_failed']);
                                $order->lines()->update(['delivery_status' => 'payment_failed']);
                            }
                            // Razorpay: stock expiry is not proof of a failed payment. The payment ledger
                            // and reconciliation command determine payment state, independently of stock.
                            return 1;
                        });
                    } catch (Throwable $e) {
                        $errors++;
                        Log::error('Expired reservation release failed', ['reservation_id' => $candidate->id, 'error' => $e->getMessage()]);
                    }
                }
            });
        $this->info("Released {$released} expired reservations; errors: {$errors}");
        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
