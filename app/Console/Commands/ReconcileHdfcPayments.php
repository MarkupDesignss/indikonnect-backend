<?php
namespace App\Console\Commands;
use App\Models\HdfcPaymentAttempt;
use App\Services\PaymentGateway\HdfcPaymentManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
class ReconcileHdfcPayments extends Command
{
    protected $signature='hdfc:reconcile {--attempt=} {--gateway=} {--limit=20}';
    protected $description='Verify existing HDFC orders with the original merchant and reconcile captures';
    public function handle(HdfcPaymentManager $manager): int
    {
        $q=HdfcPaymentAttempt::query();
        if ($this->option('attempt')) $q->whereKey($this->option('attempt'));
        else $q->whereIn('status',['creating','unknown','active','cancel_requested','failed','paid_review','cancelled'])->where(function($q){$q->whereNotIn('status',['cancelled','failed'])->orWhere('created_at','>=',now()->subDays(7));});
        if ($this->option('gateway')) $q->where('gateway',$this->option('gateway'));
        $rows=$q->orderBy('last_checked_at')->orderBy('id')->limit(max(1,min(100,(int)$this->option('limit'))))->get();
        $errors=0;
        foreach($rows as $a) {
            try { $r=$manager->reconcile($a); $this->line("Attempt {$a->id} / {$a->gateway}: ".$r['payment_status']); }
            catch(\Throwable $e) { $errors++; Log::warning('HDFC reconcile unavailable',['attempt_id'=>$a->id,'error'=>$e->getMessage()]); $this->warn("Attempt {$a->id}: verification pending"); }
        }
        return $errors?self::FAILURE:self::SUCCESS;
    }
}
