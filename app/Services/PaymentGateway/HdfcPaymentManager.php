<?php

namespace App\Services\PaymentGateway;

use App\Models\HdfcPaymentAttempt as Attempt;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\InventoryReservationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class HdfcPaymentManager
{
    private const GATEWAYS = ['hdfc_sg', 'hdfc_ie'];
    private const RESUMABLE = ['NEW', 'CREATED', 'STARTED', 'AUTHORIZATION_FAILED', 'AUTHENTICATION_FAILED', 'JUSPAY_DECLINED', 'USER_DROPPED'];
    private const CLOSED = ['CANCELLED', 'CANCELED', 'EXPIRED'];

    public function __construct(private CheckoutService $checkoutService) {}

    private function gateway(string $gateway): HdfcService
    {
        if (!in_array($gateway, self::GATEWAYS, true)) throw new RuntimeException('Invalid HDFC merchant');
        return new HdfcService((array) config('services.hdfc.'.($gateway === 'hdfc_ie' ? 'ie' : 'sg')), $gateway);
    }

    private function locked(int $id, callable $fn): mixed
    {
        return Cache::lock('hdfc-order-'.$id, 180)->block(10, $fn);
    }

    private function owner(Order $order, int $userId): void
    {
        abort_unless((int) $order->user_id === $userId, 403);
        abort_unless(in_array($order->payment_gateway, self::GATEWAYS, true), 409, 'Not an HDFC order');
    }

    private function canPay(Order $o): bool
    {
        return !$o->confirmed_at && !$o->cancelled_at && !$o->refunded_at
            && (float) $o->amount_paid === 0.0 && (float) $o->total_payable > 0
            && in_array($o->status, ['pending','payment_failed','failed'], true)
            && $o->created_at && $o->created_at->gt(now()->subMinutes(30));
    }

    private function reservations(Order $o): void
    {
        $lines = $o->lines()->lockForUpdate()->get();
        if ($lines->isEmpty() || $lines->contains(fn($l) => !in_array($l->delivery_status, ['pending','payment_failed','failed'], true) || $l->cancelled_at || $l->cancellation_requested_at)) throw new RuntimeException('Order lines require review');
        $held = InventoryReservation::where('order_id',$o->id)->whereIn('status',['held','consumed'])->lockForUpdate()->get();
        if ($held->contains(fn($r) => $r->status === 'consumed')) throw new RuntimeException('Inventory already consumed');
        $group = fn($rows) => $rows->groupBy(fn($r) => $r->product_id.'|'.$r->item_reference_id)->map(fn($r) => (int) $r->sum('quantity'))->sortKeys()->all();
        $minutes = max(1, (int) config('services.hdfc.reservation_minutes', 15));
        if ($group($lines) === $group($held) && $held->every(fn($r) => $r->expires_at && $r->expires_at->isFuture())) {
            $expiry = now()->addMinutes($minutes);
            InventoryReservation::whereIn('id',$held->pluck('id'))->update(['expires_at'=>$expiry]);
            $o->update(['reservation_expires_at'=>$expiry]);
            return;
        }
        $service = app(InventoryReservationService::class);
        $service->releaseForOrder($o->id);
        $r = $service->reserve($o->id, $lines->sortBy('product_id')->map(fn($l) => ['product_id'=>$l->product_id,'variant_id'=>$l->variant_id,'quantity'=>(int)$l->quantity,'item_reference_id'=>$l->item_reference_id])->values()->all(), $minutes);
        $o->update(['reservation_token'=>$r['token'],'reservation_expires_at'=>$r['expires_at']]);
    }

    private function prepare(int $id): Order
    {
        return DB::transaction(function() use($id) {
            $o = Order::with('user')->lockForUpdate()->findOrFail($id);
            abort_unless($this->canPay($o),409,'Order not eligible for payment');
            $this->reservations($o);
            $o->update(['status'=>'pending']);
            $o->lines()->whereIn('delivery_status',['failed','payment_failed'])->update(['delivery_status'=>'pending']);
            return $o;
        });
    }

    public function initiate(Order $order, int $userId): array
    {
        $this->owner($order,$userId);
        return $this->locked($order->id,function() use($order,$userId) {
            $o = Order::with('user')->findOrFail($order->id);
            $this->owner($o,$userId);
            $attempts = Attempt::where('order_id',$o->id)->latest('id')->get();
            foreach ($attempts as $a) {
                if (in_array($a->status,['paid','paid_review'],true)) return $this->state($a);
            }
            // Recheck every previously issued link, including historical failed attempts.
            $resumable = null;
            foreach ($attempts as $a) {
                $result = $this->sync($a);
                $a->refresh();
                if (in_array($a->status,['paid','paid_review'],true)) return $result;
                if ($a->status !== 'cancelled') {
                    if ($a->id === $attempts->first()->id && $a->status === 'active' && !$a->cancel_requested_at && $a->payment_link && in_array($a->gateway_status,self::RESUMABLE,true)) {
                        $resumable = $a;
                        continue;
                    }
                    abort(409,'Existing HDFC payment must be resolved before another payment');
                }
            }
            if ($resumable) {
                $this->prepare($o->id);
                $resumable->update(['expires_at'=>now()->addMinutes(max(1,(int)config('services.hdfc.local_link_ttl_minutes',15)))]);
                return $this->state($resumable->fresh(),true);
            }
            if ($attempts->isNotEmpty() && !config('services.hdfc.'.($o->payment_gateway==='hdfc_ie'?'ie':'sg').'.new_after_closed_enabled',false)) abort(409,'Bank closed the previous session; new session requires merchant-approved closure rules');
            abort_unless($this->canPay($o),409,'Order not eligible for payment');
            $gateway = $this->gateway($o->payment_gateway);
            $gateway->validateCreateOrder($o);
            $o = $this->prepare($o->id);
            $a = Attempt::create(['order_id'=>$o->id,'user_id'=>$userId,'gateway'=>$o->payment_gateway,'gateway_order_id'=>'H'.strtoupper(Str::random(19)),'status'=>'creating','amount'=>$o->total_payable,'currency'=>'INR']);
            try {
                $session = $gateway->createOrder($o,$a->gateway_order_id);
                $a->update(['session_id'=>$session['id'],'payment_link'=>$session['payment_link'],'gateway_status'=>$session['status'],'status'=>'active','expires_at'=>now()->addMinutes((int)config('services.hdfc.local_link_ttl_minutes',15))]);
                return $this->state($a,true);
            } catch(Throwable $e) {
                $a->update(['status'=>'unknown']);
                Log::error('HDFC session unresolved',['attempt_id'=>$a->id,'gateway'=>$a->gateway,'error'=>$e->getMessage()]);
                throw new RuntimeException('HDFC session unresolved; verify before retry',0,$e);
            }
        });
    }

    private function state(Attempt $a, bool $resume=false): array
    {
        $payment = match($a->status) {'paid'=>'paid','paid_review'=>'paid_review','cancelled'=>'cancelled','failed'=>'failed','cancel_requested'=>'cancel_requested','unknown','creating'=>'verification_pending',default=>'pending'};
        return ['success'=>true,'order_id'=>$a->order_id,'attempt_id'=>$a->id,'status'=>$a->status,'gateway_status'=>$a->gateway_status,'payment_status'=>$payment,'can_resume'=>$resume,'can_retry'=>false,'payment_url'=>$resume ? $a->payment_link : null,'local_link_expires_at'=>$a->expires_at?->toIso8601String()];
    }

    public function latest(Order $order,int $userId): array
    {
        $this->owner($order,$userId);
        return $this->locked($order->id,function() use($order,$userId) {
            $o=Order::findOrFail($order->id); $this->owner($o,$userId);
            $rows=Attempt::where('order_id',$o->id)->latest('id')->get();
            if ($rows->isEmpty()) return ['success'=>true,'order_id'=>$o->id,'payment_status'=>'not_started','can_retry'=>$this->canPay($o),'can_resume'=>false];
            $a=$rows->firstWhere('status','paid_review') ?? $rows->firstWhere('status','paid') ?? $rows->first();
            $result=$this->sync($a);
            // Multiple historical attempts must all be reconciled by operator before reuse.
            if ($rows->where('id','!=',$a->id)->whereNotIn('status',['cancelled'])->isNotEmpty()) { $result['can_resume']=false; $result['payment_url']=null; }
            $a->refresh();
            $otherOpen = $rows->where('id','!=',$a->id)->whereNotIn('status',['cancelled'])->isNotEmpty();
            // A local stock/link TTL expiry is not bank closure. Explicit initiate may
            // renew stock and resume the same verified bank order, never silently reissue it.
            $sameLinkEligible = $a->status==='active' && !$a->cancel_requested_at
                && $a->payment_link && in_array($a->gateway_status,self::RESUMABLE,true);
            $newAfterClosed = $a->status==='cancelled' && config('services.hdfc.'.($o->payment_gateway==='hdfc_ie'?'ie':'sg').'.new_after_closed_enabled',false);
            $result['can_retry'] = !$otherOpen && $this->canPay($o->fresh()) && ($sameLinkEligible || $newAfterClosed);
            return $result;
        });
    }

    public function cancel(Order $order,int $userId): array
    {
        $this->owner($order,$userId);
        return $this->locked($order->id,function() use($order,$userId) {
            $o=Order::findOrFail($order->id); $this->owner($o,$userId);
            $a=Attempt::where('order_id',$o->id)->latest('id')->firstOrFail();
            $result=$this->sync($a);
            $a->refresh();
            if (in_array($a->status,['paid','paid_review','cancelled'],true)) return $result;
            if (!config('services.hdfc.'.($a->gateway==='hdfc_ie'?'ie':'sg').'.cancel_enabled',false)) return $result + ['message'=>'Bank cancellation not enabled; verify existing session before retry'];
            $a->update(['status'=>'cancel_requested','cancel_requested_at'=>now()]);
            try { $this->gateway($a->gateway)->cancelOrder($a->gateway_order_id,(string)$a->user_id); return $this->sync($a); }
            catch(Throwable $e) { Log::warning('HDFC cancellation unverified',['attempt_id'=>$a->id,'error'=>$e->getMessage()]); return $this->state($a->fresh()); }
        });
    }

    /** One-time operator recovery. Not a public API. Requires documented customer/finance approval. */
    public function recoverCancelledAttempt550(): array
    {
        return $this->locked(1002544, function () {
            $a = Attempt::findOrFail(550);
            if ((int)$a->order_id !== 1002544 || $a->gateway !== 'hdfc_sg') {
                throw new RuntimeException('Unexpected attempt identity');
            }
            if ($a->status === 'paid') return $this->state($a);
            if ($a->status !== 'paid_review' || $a->gateway_status !== 'CHARGED' || $a->cancel_requested_at) {
                throw new RuntimeException('Attempt not eligible for this recovery');
            }
            $data = $this->gateway($a->gateway)->getOrderStatus($a->gateway_order_id, (string)$a->user_id);
            $id = (string)($data['order_id'] ?? data_get($data, 'order.order_id', ''));
            $status = strtoupper((string)($data['status'] ?? data_get($data, 'order.status', '')));
            $merchant = $data['merchant_id'] ?? data_get($data, 'order.merchant_id');
            $amount = $data['amount'] ?? data_get($data, 'order.amount');
            $currency = strtoupper((string)($data['currency'] ?? data_get($data, 'order.currency', '')));
            $txn = (string)($data['txn_id'] ?? data_get($data, 'order.txn_id') ?? $data['transaction_id'] ?? '');
            if ($id !== $a->gateway_order_id || $status !== 'CHARGED' ||
                ($merchant !== null && (string)$merchant !== (string)config('services.hdfc.sg.merchant_id')) ||
                !is_numeric($amount) || (int)round((float)$amount * 100) !== 9155400 || $currency !== 'INR' ||
                $txn === '' || strlen($txn) > 128 || $txn !== $a->transaction_id) {
                throw new RuntimeException('Fresh bank verification failed');
            }
            return DB::transaction(function () use ($a, $data, $txn) {
                $o = Order::withTrashed()->lockForUpdate()->findOrFail(1002544);
                $a = Attempt::whereKey(550)->lockForUpdate()->firstOrFail();
                if ($a->status !== 'paid_review' || $a->transaction_id !== $txn || $a->cancel_requested_at ||
                    $o->status !== 'cancelled' || $o->trashed() || $o->cancelled_at || $o->confirmed_at || $o->refunded_at ||
                    $o->payment_gateway !== 'hdfc_sg' || (int)$o->user_id !== (int)$a->user_id ||
                    $o->gateway_transaction_id !== $txn || (int)round((float)$o->amount_paid * 100) !== 9155400 ||
                    (int)round((float)$o->total_payable * 100) !== 9155400 || (int)round((float)$a->amount * 100) !== 9155400 ||
                    (int)round((float)$a->received_amount * 100) !== 9155400 || $a->received_currency !== 'INR' ||
                    $o->refunds()->exists() || $o->returns()->exists() ||
                    Attempt::where('order_id', $o->id)->where('id', '!=', $a->id)->exists() ||
                    Attempt::where('gateway', $a->gateway)->where('transaction_id', $txn)->where('order_id', '!=', $o->id)->exists()) {
                    throw new RuntimeException('Order/payment conflict; manual review required');
                }
                $lines = $o->lines()->lockForUpdate()->get();
                $line = $lines->first();
                if ($lines->count() !== 1 || (int)$line->id !== 1002784 || (int)$line->product_id !== 23 ||
                    (int)$line->quantity !== 1 || $line->variant_id !== null || $line->delivery_status !== 'cancelled' ||
                    $line->cancelled_at || $line->cancellation_requested_at || $line->cancellation_reason ||
                    $line->confirmed_at || $line->dispatched_at || $line->shipped_at || $line->delivered_at ||
                    (int)$line->returned_quantity !== 0 || $line->refunds()->exists()) {
                    throw new RuntimeException('Order line conflict; manual review required');
                }
                $reservations = InventoryReservation::where('order_id', $o->id)->lockForUpdate()->get();
                if ($reservations->count() !== 1 || (int)$reservations->first()->id !== 252 ||
                    $reservations->first()->status !== 'released' || $reservations->first()->consumed_at) {
                    throw new RuntimeException('Unexpected reservation history');
                }
                Log::notice('Operator recovery of accidentally cancelled HDFC order', ['order_id'=>$o->id, 'attempt_id'=>$a->id]);
                $o->update(['status'=>'pending']);
                $line->update(['delivery_status'=>'pending']);
                // Normal capture path validates the bank receipt, reserves stock and confirms the order.
                $result = $this->capture($a, $data);
                if (($result['payment_status'] ?? null) !== 'paid') {
                    throw new RuntimeException('Recovery did not confirm; check HDFC fulfillment logs');
                }
                return $result;
            });
        });
    }

    public function reconcile(Attempt $attempt): array
    {
        return $this->locked($attempt->order_id,fn()=> $this->sync($attempt->fresh()));
    }

    private function sync(Attempt $a): array
    {
        if ($a->status === 'paid') return $this->state($a);
        $o=Order::withTrashed()->findOrFail($a->order_id);
        // A receipt in review is never overwritten by a pending/failed response.
        $a->update(['last_checked_at'=>now()]);
        $data=$this->gateway($a->gateway)->getOrderStatus($a->gateway_order_id,(string)$a->user_id);
        $id=(string)($data['order_id'] ?? data_get($data,'order.order_id',''));
        $status=strtoupper((string)($data['status'] ?? data_get($data,'order.status','')));
        if ($id !== $a->gateway_order_id || $status === '') throw new RuntimeException('HDFC order identity/status mismatch');
        $merchant=$data['merchant_id'] ?? data_get($data,'order.merchant_id');
        $expected=config('services.hdfc.'.($a->gateway==='hdfc_ie'?'ie':'sg').'.merchant_id');
        if ($merchant !== null && (string)$merchant !== (string)$expected) throw new RuntimeException('HDFC merchant mismatch');
        if ($status==='CHARGED') return $this->capture($a,$data);
        if ($a->status==='paid_review') return $this->state($a);
        if (in_array($status,self::CLOSED,true)) {
            $a->update(['status'=>'cancelled','gateway_status'=>$status,'completed_at'=>now()]);
            return $this->state($a->fresh());
        }
        // Failed transaction != closed hosted order. Retain same link and do not issue a new payable order.
        $updates=['gateway_status'=>$status];
        if (!$a->cancel_requested_at && $a->payment_link && in_array($status,self::RESUMABLE,true)) $updates['status']='active';
        $a->update($updates);
        $a->refresh();
        $resume=$a->status==='active' && !$a->cancel_requested_at && $a->payment_link && $this->canPay($o) && in_array($status,self::RESUMABLE,true)
            && $a->expires_at && $a->expires_at->isFuture()
            && InventoryReservation::where('order_id',$o->id)->where('status','held')->where('expires_at','>',now())->exists();
        return $this->state($a,(bool)$resume);
    }

    private function capture(Attempt $a,array $data): array
    {
        $amount=$data['amount'] ?? data_get($data,'order.amount');
        $currency=strtoupper((string)($data['currency'] ?? data_get($data,'order.currency','')));
        $txn=(string)($data['txn_id'] ?? data_get($data,'order.txn_id') ?? $data['transaction_id'] ?? '');
        $validAmount=is_numeric($amount) && is_finite((float)$amount) && (float)$amount>0;
        if ($a->status==='paid_review' && $a->transaction_id && $a->transaction_id!==$txn) { Log::critical('HDFC conflicting charged transaction',['attempt_id'=>$a->id]); return $this->state($a); }
        $a->update(['status'=>'paid_review','gateway_status'=>'CHARGED','transaction_id'=>$txn!=='' && strlen($txn)<=128 ? $txn : null,'received_amount'=>$validAmount && (float)$amount < 1000000000000 ? $amount : null,'received_currency'=>strlen($currency)===3?$currency:null,'review_reason'=>'Verified CHARGED; fulfillment pending','completed_at'=>now()]);
        try {
            // Persist the receipt independently of stock/fulfillment.
            DB::transaction(function() use($a,$amount,$currency,$txn,$validAmount) {
                $o=Order::withTrashed()->lockForUpdate()->findOrFail($a->order_id);
                if ($validAmount && $currency==='INR' && (int)round((float)$amount*100)===(int)round((float)$a->amount*100) && (int)round((float)$amount*100)===(int)round((float)$o->total_payable*100) && $txn!=='' && strlen($txn)<=128 && $o->payment_gateway===$a->gateway && (int)$o->user_id===(int)$a->user_id && !$o->confirmed_at && !$o->trashed() && (float)$o->amount_paid===0.0 && !Attempt::where('gateway',$a->gateway)->where('transaction_id',$txn)->where('order_id','!=',$o->id)->exists() && !Attempt::where('order_id',$o->id)->where('id','!=',$a->id)->whereIn('status',['paid','paid_review'])->exists()) {
                    $o->update(['amount_paid'=>$amount,'gateway_transaction_id'=>$txn]);
                }
            });
            DB::transaction(function() use($a,$amount,$currency,$txn,$validAmount) {
                $o=Order::withTrashed()->lockForUpdate()->findOrFail($a->order_id);
                if (!$validAmount || $currency!=='INR' || (int)round((float)$amount*100)!==(int)round((float)$a->amount*100) || (int)round((float)$amount*100)!==(int)round((float)$o->total_payable*100) || $txn==='' || strlen($txn)>128) throw new RuntimeException('Capture amount/currency/transaction mismatch');
                if ($o->payment_gateway!==$a->gateway || (int)$o->user_id!==(int)$a->user_id) throw new RuntimeException('Order merchant/owner changed');
                if (Attempt::where('gateway',$a->gateway)->where('transaction_id',$txn)->where('order_id','!=',$o->id)->exists()) throw new RuntimeException('Transaction belongs to another order');
                if (Attempt::where('order_id',$o->id)->where('id','!=',$a->id)->whereIn('status',['paid','paid_review'])->exists()) throw new RuntimeException('Multiple captured payments; finance review');
                if ($o->confirmed_at || $o->status==='confirmed') {
                    if ($o->gateway_transaction_id!==$txn || (int)round((float)$o->amount_paid*100)!==(int)round((float)$amount*100)) throw new RuntimeException('Conflicting confirmed payment');
                } else {
                    if ($o->trashed() || $o->cancelled_at || $o->refunded_at || !in_array($o->status,['pending','payment_failed','failed'],true) || ((float)$o->amount_paid>0 && $o->gateway_transaction_id!==$txn)) throw new RuntimeException('Order closed or payment conflict');
                    if ($o->refunds()->exists() || $o->returns()->exists()) throw new RuntimeException('Refund or return exists');
                    $this->reservations($o);
                    $this->checkoutService->confirmOrder($o->order_reference,['gateway'=>$a->gateway,'transaction_id'=>$txn,'amount'=>(float)$amount,'method'=>'hdfc','status'=>'captured','verified_hdfc_capture'=>true]);
                    $o->refresh();
                    if (!$o->confirmed_at || $o->status!=='confirmed' || $o->gateway_transaction_id!==$txn || $o->lines()->where('delivery_status','!=','confirmed')->exists()) throw new RuntimeException('Order confirmation incomplete');
                }
                $a->update(['status'=>'paid','review_reason'=>null]);
            });
        } catch(Throwable $e) {
            $a->update(['review_reason'=>'Capture recorded; fulfillment requires review']);
            Log::error('HDFC verified capture not fulfilled',['attempt_id'=>$a->id,'order_id'=>$a->order_id,'error'=>$e->getMessage()]);
        }
        return $this->state($a->fresh());
    }
}
