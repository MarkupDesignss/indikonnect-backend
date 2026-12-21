<?php

namespace App\Services\MemberProfile;

use App\Mail\EmailVerificationOtpMail;
use App\Models\User;
use App\Services\AirtelSmsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

final class OtpService
{
    private static function mac(string $key, string $otp): string
    {
        return hash_hmac('sha256', $key . '|' . $otp, (string) config('app.key'));
    }

    /** Sends a fresh OTP; any earlier OTP for the same key stops working. */
    public static function issue(string $key, array $meta, string $channel, string $to, User $u): void
    {
        $otp = (string) random_int(100000, 999999);
        $ttl = now()->addMinutes((int) config('member_profile.otp_minutes', 10));
        Cache::put('mp:otp:' . $key, ['h' => self::mac($key, $otp), 'meta' => $meta], $ttl);
        Cache::put('mp:otpn:' . $key, 0, $ttl);
        try {
            if ($channel === 'phone') {
                if (!app(AirtelSmsService::class)->sendOtp($to, $otp)) throw new \RuntimeException('sms');
            } else {
                Mail::mailer(config('member_profile.mailer', 'mailgun'))->to($to)->send(new EmailVerificationOtpMail($u, $otp));
            }
        } catch (\Throwable $e) {
            Cache::forget('mp:otp:' . $key);
            throw new MemberProfileException('OTP_DELIVERY_FAILED', 503);
        }
    }

    /** One-shot: a correct OTP is consumed. Wrong ones count toward the attempt limit. */
    public static function check(string $key, string $otp): array
    {
        $rec = Cache::get('mp:otp:' . $key);
        if (!is_array($rec)) throw new MemberProfileException('INVALID_OR_EXPIRED_OTP', 422);
        if ((int) Cache::increment('mp:otpn:' . $key) > (int) config('member_profile.otp_attempts', 5)) {
            Cache::forget('mp:otp:' . $key);
            throw new MemberProfileException('ATTEMPTS_EXHAUSTED', 429);
        }
        if (!hash_equals($rec['h'], self::mac($key, $otp))) throw new MemberProfileException('INVALID_OR_EXPIRED_OTP', 422);
        Cache::forget('mp:otp:' . $key);
        return $rec['meta'];
    }
}
