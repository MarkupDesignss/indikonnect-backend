<?php

namespace App\Services\PaymentGateway;

use RuntimeException;

/** Normalize only authenticated v7 transaction-status responses, not browser fields. */
final class AxisPgStatus
{
    public static function parse(array $payload, string $reference, string $merchantId, int $expectedPaise, string $orderId): array
    {
        $code = $payload['statusCode'] ?? null;
        if (!is_string($code) || !preg_match('/^SPG-[0-9]{4}$/D', $code)) {
            throw new RuntimeException('Invalid Axis status code.');
        }
        $data = $payload['data'] ?? null;
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        $out = ['status_code' => $code, 'state' => 'unknown', 'transaction_id' => null, 'amount_paise' => null, 'currency' => null];
        if (!is_array($data)) {
            if ($code === 'SPG-0000') { throw new RuntimeException('Successful Axis status missing payment details.'); }
            $out['state'] = match ($code) { 'SPG-0002' => 'pending', 'SPG-0025' => 'not_found', default => 'unknown' };
            return $out;
        }
        if (($data['merchantTxnId'] ?? null) !== $reference
            || (isset($data['merchantId']) && (string) $data['merchantId'] !== $merchantId)
            || (isset($data['merchantOrderId']) && (string) $data['merchantOrderId'] !== $orderId)
            || ($data['txnType'] ?? null) !== 'PAY') {
            throw new RuntimeException('Axis payment identity or transaction type mismatch.');
        }
        $id = $data['txnReferenceId'] ?? null;
        $amount = $data['amount'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,191}$/D', $id) || str_starts_with($id, 'order_')
            || !is_numeric($amount) || !is_finite((float) $amount) || (float) $amount <= 0
            || (float) $amount > 9999999999 || abs((float) $amount * 100 - round((float) $amount * 100)) > 0.00001
            || ($data['currency'] ?? null) !== 'INR') {
            if ($code === 'SPG-0000') { throw new RuntimeException('Successful Axis status has invalid payment fields.'); }
            return $out;
        }
        $out['transaction_id'] = $id;
        $out['amount_paise'] = (int) round((float) $amount * 100);
        $out['currency'] = 'INR';
        $out['state'] = match ($code) {
            'SPG-0000' => 'captured',
            'SPG-0001' => 'failed',
            'SPG-0002' => 'pending',
            default => 'unknown',
        };
        if ($out['amount_paise'] !== $expectedPaise) { $out['state'] = $code === 'SPG-0000' ? 'amount_mismatch' : 'unknown'; }
        return $out;
    }
}
