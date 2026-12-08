<?php
// Standalone offline check of actual service methods; does not call payment API.
function config($key) { return ['services.razorpay.key_secret' => 'test-checkout-secret', 'services.razorpay.webhook_secret' => 'test-webhook-secret'][$key] ?? null; }
require __DIR__ . '/../app/Services/PaymentGateway/RazorpayService.php';
$gateway = (new ReflectionClass(App\Services\PaymentGateway\RazorpayService::class))->newInstanceWithoutConstructor();
$body = '{ "event": "payment.captured", "payload": {} }';
$sig = hash_hmac('sha256', $body, config('services.razorpay.webhook_secret'));
$checkout = hash_hmac('sha256', 'order_ABC|pay_DEF', config('services.razorpay.key_secret'));
$checks = [
    'raw webhook accepted' => $gateway->verifyWebhook($body, $sig),
    're-encoded JSON rejected' => !$gateway->verifyWebhook(json_encode(json_decode($body, true)), $sig),
    'invalid signature rejected' => !$gateway->verifyWebhook($body, str_repeat('0', 64)),
    'missing signature rejected' => !$gateway->verifyWebhook($body, null),
    'correct checkout signature accepted' => $gateway->verifyCheckoutSignature('order_ABC', 'pay_DEF', $checkout),
    'wrong checkout order rejected' => !$gateway->verifyCheckoutSignature('order_OTHER', 'pay_DEF', $checkout),
];
foreach ($checks as $label => $passed) { echo ($passed ? 'PASS ' : 'FAIL ') . $label . PHP_EOL; }
exit(in_array(false, $checks, true) ? 1 : 0);
