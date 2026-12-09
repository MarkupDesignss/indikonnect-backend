<?php
// Run from project root: php tests/standalone/registration_contact_test.php
require __DIR__ . '/../../app/Services/Identity/RegistrationContact.php';
use App\Services\Identity\RegistrationContact as C;
$tests = [
    ['9876543210', '+919876543210'],
    ['+919876543210', '+919876543210'],
    ['91 9876543210', '+919876543210'],
    ['09876543210', '+919876543210'],
    ['00919876543210', '+919876543210'],
    ['98765 43210', '+919876543210'],
    ['+91-98765-43210', '+919876543210'],
    ['(+91) 98765 43210', '+919876543210'],
    ['98765.43210', '+919876543210'],
    ["+91\t9876543210", '+919876543210'],
    ['+44 7700 900123', '+447700900123'],
    ['+1 9876543210', '+19876543210'],
    ['+911234567890', '+911234567890'],
    ['1234567890', '+911234567890'],
    ['not-a-phone', 'not-a-phone'],
    ['', ''],
];
$count = 0;
$eq = function ($actual, $expected, $description) use (&$count) {
    if ($actual !== $expected) { fwrite(STDERR, "FAIL: $description\n"); exit(1); }
    ++$count;
};
foreach ($tests as [$input, $expected]) {
    $eq(C::phoneKey($input), $expected, 'phone: '.$input);
}
$eq(C::emailKey('  EXAMPLE@Example.COM '), 'example@example.com', 'case/space email');
$eq(C::emailKey('example+tag@example.com'), 'example+tag@example.com', 'do not collapse plus tags');
$eq(C::phoneAliases('9876543210'), ['+919876543210','9876543210','919876543210','09876543210','00919876543210'], 'all local aliases');
$eq(C::legacyPhoneKey('9876543210'), '+919876543210', 'original legacy hash algorithm');
$eq(C::legacyPhoneKey('+91 9876543210'), '+91 9876543210', 'preserve formatted legacy HMAC');
$eq(C::legacyPhoneKey('1234567890'), '1234567890', 'preserve invalid legacy number hash');
$eq(C::phoneKey('9876543211'), '+919876543211', 'different number remains different');
echo "PASS: $count normalization and compatibility assertions. No database accessed.\n";
