<?php

namespace App\Services\MemberProfile;

/** Pure helpers: normalising, masking, fingerprints. Fingerprints match AuthController::registrationKycHash. */
final class Identifiers
{
    public static function baseBa(?string $ba): ?string
    {
        $ba = strtoupper(trim((string) $ba));
        $ba = preg_replace('/-00[123]$/D', '', $ba);
        return preg_match('/^[A-Z0-9]{4,50}$/D', (string) $ba) ? $ba : null;
    }

    public static function aadhaar(?string $v): ?string
    {
        $v = preg_replace('/[\s-]+/u', '', strtoupper(trim((string) $v)));
        return preg_match('/^[0-9]{12}$/D', (string) $v) && self::verhoeff($v) ? $v : null;
    }

    public static function pan(?string $v): ?string
    {
        $v = strtoupper(trim((string) $v));
        return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D', $v) ? $v : null;
    }

    public static function ifsc(?string $v): ?string
    {
        $v = strtoupper(trim((string) $v));
        return preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $v) ? $v : null;
    }

    public static function account(?string $v): ?string
    {
        $v = preg_replace('/[\s-]+/', '', trim((string) $v));
        return preg_match('/^[0-9]{6,34}$/D', (string) $v) ? $v : null;
    }

    public static function phone(?string $v): ?string
    {
        $c = preg_replace('/[\s().-]+/u', '', trim((string) $v));
        return preg_match('/^(?:\+91|0091|91|0)?([6-9][0-9]{9})$/D', (string) $c, $m) ? '+91' . $m[1] : null;
    }

    public static function email(?string $v): ?string
    {
        $v = strtolower(trim((string) $v));
        return filter_var($v, FILTER_VALIDATE_EMAIL) && strlen($v) <= 191 ? $v : null;
    }

    /** Same algorithm as AuthController::registrationKycHash (type: aadhaar|pan). */
    public static function localHash(string $type, string $normalized): string
    {
        return hash_hmac('sha256', 'indiekonnect:kyc:v1:' . $type . ':' . $normalized, (string) config('app.key'));
    }

    /** Every hash an existing row may carry for this value (imported plain sha256, or local HMAC). */
    public static function hashCandidates(string $type, string $normalized): array
    {
        return [strtolower(hash('sha256', $normalized)), strtolower(self::localHash($type, $normalized))];
    }

    public static function maskEmail(?string $e): ?string
    {
        if (!$e || !str_contains($e, '@')) return null;
        [$l, $d] = explode('@', $e, 2);
        return mb_substr($l, 0, 1) . '***@' . mb_substr($d, 0, 1) . '***' . (str_contains($d, '.') ? substr($d, strrpos($d, '.')) : '');
    }

    public static function maskPhone(?string $p): ?string
    {
        $p = preg_replace('/\D+/', '', (string) $p);
        return strlen($p) >= 4 ? str_repeat('*', 6) . substr($p, -4) : null;
    }

    public static function maskLast4(?string $last4, string $prefix): ?string
    {
        return $last4 ? $prefix . $last4 : null;
    }

    public static function blank($v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** Verhoeff checksum used by Aadhaar numbers. */
    public static function verhoeff(string $num): bool
    {
        static $d = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],
            [5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
        static $p = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
            [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
        $c = 0;
        foreach (array_reverse(str_split($num)) as $i => $ch) {
            $c = $d[$c][$p[$i % 8][(int) $ch]];
        }
        return $c === 0;
    }
}
