<?php
namespace App\Console\Commands;
use App\Models\HdfcPaymentAttempt;
use App\Services\PaymentGateway\HdfcService;
use Illuminate\Console\Command;
class HdfcDoctor extends Command
{
    protected $signature='hdfc:doctor {--attempt=}';
    protected $description='Read-only HDFC configuration/status diagnostic; never creates a charge';
    public function handle(): int
    {
        $bad=false;
        foreach(['sg','ie'] as $key) {
            $c=(array)config('services.hdfc.'.$key);
            $this->info('Merchant '.$key);
            foreach(['base_url','api_key','merchant_id','payment_page_client_id','return_url','webhook_username','webhook_password'] as $field) {
                $ok=isset($c[$field]) && trim((string)$c[$field])!=='';
                $this->line($field.': '.($ok?'configured':'MISSING')); $bad=$bad||!$ok;
            }
            $this->line('Endpoint: '.($c['base_url']??'').($c['session_path']??'/session'));
        }
        if ($this->option('attempt')) {
            $a=HdfcPaymentAttempt::findOrFail($this->option('attempt'));
            try {
                $key=$a->gateway==='hdfc_ie'?'ie':'sg';
                $data=(new HdfcService((array)config('services.hdfc.'.$key),$a->gateway))->getOrderStatus($a->gateway_order_id,(string)$a->user_id);
                $this->line(json_encode(['attempt_id'=>$a->id,'gateway'=>$a->gateway,'order_matches'=>($data['order_id']??null)===$a->gateway_order_id,'status'=>$data['status']??null,'amount'=>$data['amount']??null,'currency'=>$data['currency']??null,'txn_id_present'=>!empty($data['txn_id'])],JSON_PRETTY_PRINT));
            } catch(\Throwable $e) {$this->error($e->getMessage());$bad=true;}
        }
        return $bad?self::FAILURE:self::SUCCESS;
    }
}
