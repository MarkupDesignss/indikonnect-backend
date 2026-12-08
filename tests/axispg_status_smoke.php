<?php
// Standalone contract smoke tests; no database, Laravel or gateway calls.
require __DIR__ . '/../app/Services/PaymentGateway/AxisPgStatus.php';
require __DIR__ . '/../app/Services/PaymentGateway/AxisPgService.php';
use App\Services\PaymentGateway\AxisPgStatus;
use App\Services\PaymentGateway\AxisPgService;

$count = 0;
function check(bool $pass, string $label): void {
    global $count;
    if (!$pass) { throw new RuntimeException('FAILED: ' . $label); }
    $count++; echo "PASS: $label\n";
}
function rejects(callable $fn, string $label): void {
    try { $fn(); } catch (RuntimeException $e) { check(true, $label); return; }
    check(false, $label);
}
$payload = ['statusCode' => 'SPG-0000', 'data' => ['merchantTxnId' => 'ORDTEST', 'merchantOrderId' => '42', 'merchantId' => 'MERTEST', 'txnType' => 'PAY', 'txnReferenceId' => 'FC123', 'amount' => 125.50, 'currency' => 'INR']];
$parse = fn ($p) => AxisPgStatus::parse($p, 'ORDTEST', 'MERTEST', 12550, '42');
check($parse($payload)['state'] === 'captured' && $parse($payload)['amount_paise'] === 12550, 'exact payment amount normalized to paise');
$p = $payload; $p['data'] = json_encode($p['data']); check($parse($p)['state'] === 'captured', 'JSON string data supported');
$p = $payload; $p['data']['amount'] = 1; check($parse($p)['state'] === 'amount_mismatch', 'mismatched captured amount held for review');
$p = $payload; $p['data']['amount'] = '125.501'; rejects(fn () => $parse($p), 'fractional paise rejected');
$p = $payload; $p['data']['merchantTxnId'] = 'OTHER'; rejects(fn () => $parse($p), 'wrong order rejected');
$p = $payload; $p['data']['merchantId'] = 'OTHER'; rejects(fn () => $parse($p), 'wrong merchant rejected');
$p = $payload; $p['data']['merchantOrderId'] = '43'; rejects(fn () => $parse($p), 'wrong merchant order ID rejected');
$p = $payload; $p['data']['txnType'] = 'REFUND'; rejects(fn () => $parse($p), 'refund cannot confirm purchase');
$p = $payload; $p['data']['currency'] = 'USD'; rejects(fn () => $parse($p), 'foreign currency rejected');
$p = $payload; unset($p['data']['txnReferenceId']); rejects(fn () => $parse($p), 'missing transaction ID rejected');
$p = $payload; $p['statusCode'] = 'SPG-0001'; check($parse($p)['state'] === 'failed' && $parse($p)['transaction_id'] === 'FC123', 'failed attempt retains its transaction ID');
check($parse(['statusCode' => 'SPG-0002'])['state'] === 'pending', 'pending stays pending');
check($parse(['statusCode' => 'SPG-0025'])['state'] === 'not_found', 'not found does not mean paid or failed');
check($parse(['statusCode' => 'SPG-0003'])['state'] === 'unknown', 'invalid merchant does not mark order failed');
check($parse(['statusCode' => 'SPG-0041'])['state'] === 'unknown', 'merchant not authorized does not mark order failed');
rejects(fn () => $parse(['statusCode' => 'SPG-0000']), 'missing success data rejected');
// Override cryptographic decoding ONLY for testing checksum and envelope validation.
$svc = new class extends AxisPgService {
    public array $decoded = [];
    public function __construct() { $this->merchantId = 'MERTEST'; $this->merchantKey = 'test-key'; }
    public function decryptPayload(string $encData): array { if ($encData !== 'verified-jws') { throw new RuntimeException('Simulated invalid JWS'); } return $this->decoded; }
};
$envelope = ['clientId' => 'MERTEST', 'encData' => 'verified-jws'];
$svc->decoded = $payload; check($svc->decryptResponse($envelope, false) === $payload, 'documented JWS-verified status without optional checksum accepted');
rejects(fn () => $svc->decryptResponse($envelope), 'existing strict checksum default preserved');
$svc->decoded['signature'] = 'wrong'; rejects(fn () => $svc->decryptResponse($envelope, false), 'provided invalid checksum rejected');
$svc->decoded['signature'] = $svc->generateSignature($svc->decoded); check($svc->decryptResponse($envelope, false) === $svc->decoded, 'provided valid checksum accepted');
rejects(fn () => $svc->decryptResponse(['clientId'=>'WRONG', 'encData'=>'verified-jws'], false), 'wrong client ID rejected');
rejects(fn () => $svc->decryptResponse(['clientId'=>'MERTEST', 'encData'=>'bad-jws'], false), 'cryptographic verification failure propagated');
echo "$count tests passed\n";
