<?php
namespace Tests\Unit;
use App\Services\Identity\VerifiedKyc;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class VerifiedKycNormalizationTest extends TestCase {
    public function test_date_normalization():void {
        $this->assertSame('1990-01-02',VerifiedKyc::dob('02/01/1990'));
        $this->assertSame('1990-01-02',VerifiedKyc::dob('02-01-1990'));
    }
    public function test_invalid_date_fails_closed():void {
        $this->expectException(ValidationException::class);VerifiedKyc::dob('31/02/1990');
    }
    public function test_bank_canonicalizes_branch_and_preserves_leading_zeroes():void {
        $this->assertSame(VerifiedKyc::bankKey('ABCD0001234','00123456'),VerifiedKyc::bankKey('ABCD0009999','00123456'));
        $this->assertNotSame(VerifiedKyc::bankKey('ABCD0001234','00123456'),VerifiedKyc::bankKey('ABCD0001234','123456'));
        $this->assertNotSame(VerifiedKyc::bankKey('ABCD0001234','00123456'),VerifiedKyc::bankKey('WXYZ0001234','00123456'));
    }
    public function test_invalid_bank_fails_closed():void {
        $this->expectException(ValidationException::class);VerifiedKyc::bankKey('INVALID','00123456');
    }
    public function test_fingerprints_are_domain_separated():void {
        config(['digilocker.fingerprint_key'=>str_repeat('x',64)]);
        $this->assertNotSame(VerifiedKyc::fingerprint('pan','example'),VerifiedKyc::fingerprint('subject','example'));
        $this->assertSame(VerifiedKyc::fingerprint('pan','example'),VerifiedKyc::fingerprint('pan','example'));
    }
}
