<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HdfcPaymentAttempt;
use App\Services\PaymentGateway\HdfcService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class HdfcDoctor extends Command
{
    protected $signature = 'hdfc:doctor {--attempt=} {--latest : Read status of the latest existing attempt for each merchant} {--gateway= : hdfc_sg or hdfc_ie}';
    protected $description = 'Read-only HDFC configuration, schema and bank status checks; never creates a charge';

    public function handle(): int
    {
        $gateway = $this->option('gateway');
        if ($gateway && !in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {
            $this->error('Invalid gateway');
            return self::FAILURE;
        }
        if ($this->option('latest') && $this->option('attempt')) {
            $this->error('Use either --latest or --attempt.');
            return self::FAILURE;
        }
        $bad = false;
        $keys = $gateway ? [substr($gateway, 5)] : ['sg', 'ie'];
        foreach ($keys as $key) {
            $c = (array) config('services.hdfc.'.$key);
            $this->info('Merchant hdfc_'.$key);
            foreach (['base_url','api_key','merchant_id','payment_page_client_id','return_url','webhook_username','webhook_password'] as $field) {
                $ok = isset($c[$field]) && trim((string) $c[$field]) !== '';
                if ($ok && in_array($field, ['base_url','return_url'], true)) {
                    $ok = filter_var($c[$field], FILTER_VALIDATE_URL) !== false
                        && parse_url($c[$field], PHP_URL_SCHEME) === 'https'
                        && parse_url($c[$field], PHP_URL_USER) === null
                        && parse_url($c[$field], PHP_URL_QUERY) === null;
                }
                $this->line($field.': '.($ok ? 'configured' : 'MISSING/INVALID'));
                $bad = $bad || !$ok;
            }
            $session = '/'.ltrim((string) ($c['session_path'] ?? '/session'), '/');
            $this->line('Basic Auth session path: '.($session === '/session' ? '/session' : 'NONSTANDARD - confirm with bank'));
            if ($session === '/v4/session') {
                $this->error('JWT session path cannot be used with this Basic Auth service.');
                $bad = true;
            }
        }
        $sg = (array) config('services.hdfc.sg');
        $ie = (array) config('services.hdfc.ie');
        if (!empty($sg['merchant_id']) && ($sg['merchant_id'] ?? null) === ($ie['merchant_id'] ?? null)) {
            $this->warn('Both merchant IDs are identical; confirm merchant mapping.');
        }
        if (!empty($sg['webhook_username']) && !empty($sg['webhook_password']) && ($sg['webhook_username'] ?? null) === ($ie['webhook_username'] ?? null) && ($sg['webhook_password'] ?? null) === ($ie['webhook_password'] ?? null)) {
            $this->warn('Both merchants share webhook credentials; configure separate credentials.');
        }
        $this->line('Cache driver: '.config('cache.default'));
        $this->line('Reconciliation enabled: '.(config('services.hdfc.reconcile_enabled') ? 'yes' : 'no'));
        try {
            $ready = Schema::hasTable('hdfc_payment_attempts') && Schema::hasColumns('hdfc_payment_attempts', ['received_amount','received_currency','review_reason','last_checked_at']) && Schema::hasTable('hdfc_checkout_requests');
            $this->line('HDFC schema: '.($ready ? 'ready' : 'migration pending'));
            $bad = $bad || !$ready;
            if (($this->option('latest') || $this->option('attempt')) && !Schema::hasTable('hdfc_payment_attempts')) return self::FAILURE;
            if ($this->option('attempt')) {
                $a = HdfcPaymentAttempt::find($this->option('attempt'));
                if (!$a || !in_array($a->gateway, ['hdfc_sg','hdfc_ie'], true) || ($gateway && $a->gateway !== $gateway)) {
                    $this->error('Attempt not found for selected merchant.');
                    return self::FAILURE;
                }
                $bad = !$this->probe($a) || $bad;
            } elseif ($this->option('latest')) {
                foreach ($keys as $key) {
                    $a = HdfcPaymentAttempt::where('gateway','hdfc_'.$key)->latest('id')->first();
                    if (!$a) {
                        $this->warn('hdfc_'.$key.': no existing attempt; bank connectivity not verified');
                        $bad = true;
                        continue;
                    }
                    $bad = !$this->probe($a) || $bad;
                }
            } else {
                $this->line('No bank request made. Use --latest or --attempt=ID for read-only connectivity check.');
            }
        } catch (\Throwable $e) {
            $this->error('Database or schema check failed ('.class_basename($e).').');
            $bad = true;
        }
        return $bad ? self::FAILURE : self::SUCCESS;
    }

    private function probe(HdfcPaymentAttempt $a): bool
    {
        $this->info('Bank status check: '.$a->gateway.' / local attempt '.$a->id);
        try {
            $key = $a->gateway === 'hdfc_ie' ? 'ie' : 'sg';
            $data = (new HdfcService((array) config('services.hdfc.'.$key), $a->gateway))->getOrderStatus($a->gateway_order_id, (string) $a->user_id);
            $status = strtoupper((string) ($data['status'] ?? data_get($data,'order.status','')));
            $orderMatches = (string) ($data['order_id'] ?? data_get($data,'order.order_id','')) === $a->gateway_order_id;
            $amount = $data['amount'] ?? data_get($data,'order.amount');
            $amountMatches = is_numeric($amount) && (int) round((float) $amount * 100) === (int) round((float) $a->amount * 100);
            $currencyMatches = strtoupper((string) ($data['currency'] ?? data_get($data,'order.currency',''))) === 'INR';
            $txn = $data['txn_id'] ?? data_get($data,'order.txn_id') ?? $data['transaction_id'] ?? null;
            $merchant = $data['merchant_id'] ?? data_get($data,'order.merchant_id');
            $merchantMatches = $merchant === null ? null : (string) $merchant === (string) config('services.hdfc.'.$key.'.merchant_id');
            $this->line(json_encode(['http'=>'2xx','order_matches'=>$orderMatches,'merchant_matches_if_returned'=>$merchantMatches,'bank_status'=>preg_match('/^[A-Z0-9_]{1,64}$/D',$status) ? $status : 'MISSING/INVALID','local_status'=>$a->status,'amount_matches'=>$amountMatches,'currency_matches'=>$currencyMatches,'txn_id_present'=>!empty($txn)], JSON_PRETTY_PRINT));
            return $orderMatches && $merchantMatches !== false && $status !== '' && ($status !== 'CHARGED' || ($amountMatches && $currencyMatches && !empty($txn)));
        } catch (\Throwable $e) {
            // Never print HTTP bodies, tokens, request headers, or customer information.
            if (preg_match('/^HDFC get-order-status HTTP (\d{3})$/D', $e->getMessage(), $m)) {
                $this->error('Bank HTTP '.$m[1].'; payment not verified.');
            } else {
                $this->error('Bank status unavailable ('.class_basename($e).'); payment not verified.');
            }
            return false;
        }
    }
}
