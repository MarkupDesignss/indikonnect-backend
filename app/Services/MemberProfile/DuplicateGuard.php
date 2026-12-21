<?php

namespace App\Services\MemberProfile;

use App\Services\Identity\RegistrationContact;
use App\Services\Identity\VerifiedKyc as K;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Whole-database duplicate checks for contact, Aadhaar, PAN and bank account.
 * Every check excludes ONLY the member's own user id, whatever the other row's role/status is.
 * Throws MemberProfileException: 409 DUPLICATE_* or 503 when a stored value cannot be read.
 */
final class DuplicateGuard
{
    private static function dup(string $code): never
    {
        throw new MemberProfileException($code, 409);
    }

    private static function unreadable(string $what): never
    {
        Log::warning('[MemberProfile] duplicate check unavailable', ['check' => $what]);
        throw new MemberProfileException('CHECK_UNAVAILABLE', 503);
    }

    // ------------------------------------------------------------- advisory locks

    /** Serialises concurrent submissions of the same identifier (MySQL GET_LOCK). */
    public static function lock(string $scope, array &$held): void
    {
        $key = 'mp:' . substr(hash_hmac('sha256', $scope, (string) config('app.key')), 0, 48);
        if (in_array($key, $held, true)) return;
        try {
            $ok = (int) (DB::connection()->selectOne('SELECT GET_LOCK(?, 5) AS a', [$key], false)->a ?? 0);
        } catch (\Throwable $e) {
            self::unreadable('lock');
        }
        if ($ok !== 1) throw new MemberProfileException('BUSY', 429);
        $held[] = $key;
    }

    public static function release(array $held): void
    {
        foreach (array_reverse($held) as $key) {
            try { DB::connection()->selectOne('SELECT RELEASE_LOCK(?) AS r', [$key], false); } catch (\Throwable $e) {}
        }
    }

    // ------------------------------------------------------------------ contact

    public static function contact(string $field, string $value, int $uid): void
    {
        $code = 'DUPLICATE_' . strtoupper($field);
        $phone = $field === 'phone';
        $aliases = $phone ? RegistrationContact::phoneAliases($value) : [$value];

        if (RegistrationContact::query($field, $value)->useWritePdo()->where('id', '<>', $uid)->exists()) self::dup($code);

        if (Schema::hasTable('admins') && Schema::hasColumn('admins', $field)) {
            $q = DB::table('admins')->useWritePdo();
            $phone ? $q->whereIn(DB::raw('TRIM(phone)'), $aliases) : $q->whereRaw('LOWER(TRIM(email)) = ?', [$value]);
            if ($q->exists()) self::dup($code);
        }

        $cols = $phone ? ['phone', 'new_phone', 'mobile', 'contact_number'] : ['email', 'new_email'];
        foreach (['rejected_users', 'correction_requests', 'registration_pending_applications', 'registration_manual_application_details'] as $table) {
            if (!Schema::hasTable($table)) continue;
            foreach ($cols as $col) {
                if (!Schema::hasColumn($table, $col)) continue;
                $q = DB::table($table)->useWritePdo();
                if (Schema::hasColumn($table, 'user_id')) $q->where(fn($w) => $w->whereNull('user_id')->orWhere('user_id', '<>', $uid));
                $phone ? $q->whereIn(DB::raw("REGEXP_REPLACE(`$col`,'[[:space:]().-]','')"), $aliases)
                       : $q->whereRaw("LOWER(TRIM(`$col`)) = ?", [$value]);
                if ($q->exists()) self::dup($code);
            }
        }

        if (Schema::hasTable('legacy_import_customers_bas')) {
            $path = $phone ? '$.contact_number' : '$.email';
            $expr = "JSON_UNQUOTE(JSON_EXTRACT(source_data,'$path'))";
            $q = DB::table('legacy_import_customers_bas')->useWritePdo()
                ->where(fn($w) => $w->whereNull('user_id')->orWhere('user_id', '<>', $uid));
            $phone ? $q->whereIn(DB::raw("REGEXP_REPLACE($expr,'[[:space:]().-]','')"), $aliases)
                   : $q->whereRaw("LOWER(TRIM($expr)) = ?", [$value]);
            if ($q->exists()) self::dup($code);
        }
    }

    // ------------------------------------------------------------ Aadhaar / PAN

    /** Plain value from stored plaintext, encrypt() or encryptString() data. */
    public static function readKyc(string $type, mixed $stored): ?string
    {
        $norm = fn($v) => is_string($v) || is_int($v) ? self::norm($type, (string) $v) : null;
        if (!is_string($stored) || trim($stored) === '') return null;
        if (($p = $norm($stored)) !== null) return $p;
        try {
            $d = Crypt::decrypt($stored, false);
            if (($p = $norm($d)) !== null) return $p;
            if (is_string($d) && preg_match('/^s:[0-9]+:"([^"]*)";$/sD', $d, $m)) return $norm($m[1]);
        } catch (\Throwable $e) {
        }
        return null;
    }

    private static function norm(string $type, string $v): ?string
    {
        $v = strtoupper(trim($v));
        if ($type === 'aadhaar') {
            $v = preg_replace('/[\s-]+/', '', $v);
            return preg_match('/^[0-9]{12}$/D', $v) ? $v : null;
        }
        return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D', $v) ? $v : null;
    }

    public static function kyc(string $type, string $value, int $uid): void
    {
        $strict = (bool) config('member_profile.strict_unreadable', true);
        $code = 'DUPLICATE_' . strtoupper($type);
        $legacyCol = $type === 'aadhaar' ? 'complete_aadhar_card' : 'complete_pan_card';
        $encCol = 'encrypted_' . $type;
        $hashCol = $type . '_hash';
        $unreadable = false;

        $scan = function ($rows, string $col) use ($type, $value, $code, &$unreadable): void {
            foreach ($rows as $r) {
                $plain = self::readKyc($type, $r->{$col});
                if ($plain !== null && hash_equals($plain, $value)) self::dup($code);
                if ($plain === null && !in_array(trim((string) $r->{$col}), ['', '-', '0', 'NULL', 'N/A'], true)) $unreadable = true;
            }
        };
        $scan(DB::table('users')->useWritePdo()->where('id', '<>', $uid)->whereNotNull($legacyCol)->where($legacyCol, '<>', '')
            ->select('id', $legacyCol)->lazyById(250), $legacyCol);
        $scan(DB::table('distributor_profiles')->useWritePdo()->where('user_id', '<>', $uid)->whereNotNull($encCol)->where($encCol, '<>', '')
            ->select('id', $encCol)->lazyById(250), $encCol);

        // Imported / local fingerprints. A plain-sha256 match is conclusive; a non-match proves nothing about unknown algorithms.
        $cands = Identifiers::hashCandidates($type, $value);
        if (DB::table('distributor_profiles')->useWritePdo()->where('user_id', '<>', $uid)->whereIn($hashCol, $cands)->exists()) self::dup($code);
        if (Schema::hasTable('legacy_import_customers_bas')
            && DB::table('legacy_import_customers_bas')->useWritePdo()
                ->where(fn($w) => $w->whereNull('user_id')->orWhere('user_id', '<>', $uid))
                ->whereRaw("LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.$hashCol')))) IN (?, ?)", $cands)->exists()) self::dup($code);

        if ($type === 'pan') {
            if (Schema::hasTable('registration_manual_kyc_reviews')) {
                $scan(DB::table('registration_manual_kyc_reviews')->useWritePdo()->where('user_id', '<>', $uid)
                    ->whereNotNull('encrypted_pan')->select('user_id', 'encrypted_pan')->lazyById(250, 'user_id'), 'encrypted_pan');
            }
            try {
                $fp = K::fingerprint('pan', $value);
                foreach (['idk_kyc_evidence', 'idk_manual_verified_evidence'] as $t) {
                    if (Schema::hasTable($t) && DB::table($t)->useWritePdo()->where('user_id', '<>', $uid)->where('pan_fingerprint', $fp)->exists()) self::dup($code);
                }
                if (Schema::hasTable('idk_kyc_claims')
                    && DB::table('idk_kyc_claims')->useWritePdo()->where('user_id', '<>', $uid)->where('kind', 'pan')->where('fingerprint', $fp)->exists()) self::dup($code);
            } catch (MemberProfileException $e) {
                throw $e;
            } catch (\Throwable $e) {
                if ($strict) self::unreadable('pan_fingerprint');
            }
        }
        if ($unreadable && $strict) self::unreadable($type . '_scan');
    }

    // --------------------------------------------------------------------- bank

    public static function bank(string $ifsc, string $account, int $uid): void
    {
        $strict = (bool) config('member_profile.strict_unreadable', true);
        $unreadable = false;

        // Digits are compared across ALL banks and branches: one account number, one member.
        $same = function (?string $plain) use (&$unreadable, $account): void {
            $plain = $plain === null ? null : preg_replace('/[\s-]+/', '', $plain);
            if ($plain !== null && preg_match('/^[0-9]{6,34}$/D', $plain)) {
                if (hash_equals($plain, $account)) self::dup('DUPLICATE_BANK');
            } else {
                $unreadable = true;
            }
        };
        foreach (DB::table('distributor_profiles')->useWritePdo()->where('user_id', '<>', $uid)
            ->where(fn($q) => $q->where(fn($x) => $x->whereNotNull('encrypted_bank_account')->where('encrypted_bank_account', '<>', ''))
                ->orWhere(fn($x) => $x->whereNotNull('complete_bank_account')->where('complete_bank_account', '<>', '')))
            ->select('id', 'encrypted_bank_account', 'complete_bank_account')->lazyById(250) as $row) {
            foreach ([$row->encrypted_bank_account, $row->complete_bank_account] as $stored) {
                if (trim((string) $stored) !== '') $same(K::readStored($stored));
            }
        }
        if (Schema::hasTable('registration_manual_application_details')) {
            foreach (DB::table('registration_manual_application_details')->useWritePdo()->where('user_id', '<>', $uid)
                ->select('user_id', 'bank_payload')->lazyById(250, 'user_id') as $row) {
                try {
                    $b = json_decode(Crypt::decryptString($row->bank_payload), true, 16, JSON_THROW_ON_ERROR);
                    $same(is_string($b['account_number'] ?? null) ? $b['account_number'] : null);
                } catch (\Throwable $e) {
                    $unreadable = true;
                }
            }
        }
        if (Schema::hasTable('legacy_import_customers_bas')) {
            $q = DB::table('legacy_import_customers_bas')->useWritePdo()->where(fn($w) => $w->whereNull('user_id')->orWhere('user_id', '<>', $uid));
            if ($q->whereRaw("REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.bank_account_number_decrypted')),'[[:space:]-]','')=?", [$account])->exists()) self::dup('DUPLICATE_BANK');
        }
        try {
            $bankFp = K::fingerprint('bank', K::bankKey($ifsc, $account));
            $digitsFp = K::fingerprint('bank_digits', $account);
            foreach (['idk_kyc_evidence', 'idk_manual_verified_evidence', 'registration_manual_application_details'] as $t) {
                if (Schema::hasTable($t) && DB::table($t)->useWritePdo()->where('user_id', '<>', $uid)->where('bank_fingerprint', $bankFp)->exists()) self::dup('DUPLICATE_BANK');
            }
            if (Schema::hasTable('idk_kyc_claims')
                && DB::table('idk_kyc_claims')->useWritePdo()->where('user_id', '<>', $uid)
                    ->where(fn($w) => $w->where(['kind' => 'bank', 'fingerprint' => $bankFp])->orWhere(['kind' => 'bank_digits', 'fingerprint' => $digitsFp]))->exists()) self::dup('DUPLICATE_BANK');
        } catch (MemberProfileException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($strict) self::unreadable('bank_fingerprint');
        }
        if ($unreadable && $strict) self::unreadable('bank_scan');
    }
}
