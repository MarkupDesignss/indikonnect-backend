<?php
namespace Tests\Feature;
use App\Models\Order;
use App\Models\User;
use App\Services\PaymentGateway\HdfcService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class HdfcGatewayTest extends TestCase
{
    private function service(string $gateway='hdfc_sg'): HdfcService
    {
        return new HdfcService(['base_url'=>'https://example.test','merchant_id'=>$gateway,'api_key'=>'test-secret','payment_page_client_id'=>$gateway,'return_url'=>'https://example.test/return','session_path'=>'/session'],$gateway);
    }
    public function test_session_uses_original_merchant_and_customer_routing(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://example.test/session'=>Http::response(['id'=>'session1','order_id'=>'H123','status'=>'NEW','payment_links'=>['web'=>'https://example.test/pay']])]);
        $o=new Order(['user_id'=>12,'total_payable'=>100.25,'order_reference'=>'LOCAL123']);
        $u=new User(); $u->forceFill(['email'=>'test@example.test','full_name'=>'Test','phone'=>'9999999999']); $o->setRelation('user',$u);
        $result=$this->service('hdfc_ie')->createOrder($o,'H123');
        $this->assertSame('https://example.test/pay',$result['payment_link']);
        Http::assertSent(fn($r)=>$r->hasHeader('x-merchantid','hdfc_ie') && $r->hasHeader('x-customerid','12') && $r->hasHeader('x-routing-id','12') && $r['order_id']==='H123' && $r['amount']==='100.25');
    }
    public function test_status_404_is_not_cancellation(): void
    {
        Http::preventStrayRequests(); Http::fake(['*'=>Http::response([],404)]);
        $this->expectException(\RuntimeException::class); $this->expectExceptionMessage('HTTP 404');
        $this->service()->getOrderStatus('H123','12');
    }
    public function test_redirect_is_not_successful_bank_response(): void
    {
        Http::preventStrayRequests(); Http::fake(['*'=>Http::response([],302,['Location'=>'https://example.test/elsewhere'])]);
        $this->expectException(\RuntimeException::class); $this->expectExceptionMessage('HTTP 302');
        $this->service()->getOrderStatus('H123','12');
    }
}
