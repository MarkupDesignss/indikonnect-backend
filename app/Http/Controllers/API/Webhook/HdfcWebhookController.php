<?php
namespace App\Http\Controllers\API\Webhook;

use App\Http\Controllers\Controller;
use App\Models\HdfcPaymentAttempt;
use App\Services\PaymentGateway\HdfcPaymentManager;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class HdfcWebhookController extends Controller
{
    public function __construct(private HdfcPaymentManager $manager) {}

    private function attempt(Request $r): ?HdfcPaymentAttempt
    {
        $id=$r->input('content.order.order_id') ?? $r->input('order.order_id') ?? $r->input('data.order.order_id') ?? $r->input('order_id');
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9]{1,20}$/D',$id)) return null;
        return HdfcPaymentAttempt::where('gateway_order_id',$id)->first();
    }

    private function authMerchant(Request $r,string $key): bool
    {
        $u=(string)config("services.hdfc.$key.webhook_username");
        $p=(string)config("services.hdfc.$key.webhook_password");
        return $u!=='' && $p!=='' && hash_equals($u,(string)$r->getUser()) && hash_equals($p,(string)$r->getPassword());
    }

    public function handle(Request $r): JsonResponse
    {
        $sg=$this->authMerchant($r,'sg'); $ie=$this->authMerchant($r,'ie');
        if (!$sg && !$ie) return response()->json(['error'=>'unauthorized'],401);
        $a=$this->attempt($r);
        if (!$a) return response()->json(['error'=>'unrecognized order'],404);
        if (($a->gateway==='hdfc_sg' && !$sg) || ($a->gateway==='hdfc_ie' && !$ie) || ($r->routeIs('hdfc.webhook.sg') && $a->gateway!=='hdfc_sg') || ($r->routeIs('hdfc.webhook.ie') && $a->gateway!=='hdfc_ie')) return response()->json(['error'=>'unauthorized merchant'],403);
        try { $result=$this->manager->reconcile($a); return response()->json(['acknowledged'=>true,'payment_status'=>$result['payment_status']]); }
        catch(\Throwable $e) { Log::warning('HDFC webhook verification pending',['attempt_id'=>$a->id,'error'=>$e->getMessage()]); return response()->json(['acknowledged'=>false],503); }
    }

    public function browserReturn(Request $r)
    {
        $a=$this->attempt($r); $status='verification_pending';
        if ($a && (($r->routeIs('hdfc.return.sg','hdfc.cancel.sg') && $a->gateway!=='hdfc_sg') || ($r->routeIs('hdfc.return.ie','hdfc.cancel.ie') && $a->gateway!=='hdfc_ie'))) {
            abort(400,'HDFC merchant return mismatch');
        }
        $order=$a?->order;
        if ($a) {
            try { $status=$this->manager->reconcile($a)['payment_status']; }
            catch(\Throwable $e) { Log::warning('HDFC return verification pending',['attempt_id'=>$a->id]); }
        }
        $key=$a?->gateway==='hdfc_ie'?'ie':'sg';
        $url=(string)config("services.hdfc.$key.frontend_result_url");
        if (!$url) $url=rtrim((string)config('services.hdfc.'.($order?->user?->account_type==='distributor'?'distributor_frontend_url':'customer_frontend_url')),'/').'/checkout/';
        abort_unless(filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_SCHEME)==='https' && parse_url($url,PHP_URL_FRAGMENT)===null,500,'Frontend URL missing');
        $query=http_build_query(['session'=>'true','gateway'=>'hdfc','payment_status'=>$status,'order_id'=>$a?->order_id,'order_reference'=>$order?->order_reference,'attempt_id'=>$a?->id,'show_repay'=>'false','cancelled'=>$status==='cancelled'?'true':'false']);
        return redirect()->away($url.(str_contains($url,'?')?'&':'?').$query,303)->header('Cache-Control','no-store')->header('Referrer-Policy','no-referrer');
    }
}
