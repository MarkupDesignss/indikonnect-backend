<?php

namespace App\Services\MemberProfile;

use App\Models\DistributorProfile;
use App\Models\User;
use App\Services\Identity\RegistrationContact;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Reads what is missing for a distributor and fills ONLY the missing (null/empty) columns.
 * A value that is already on file is never changed here: it is returned read-only.
 */
final class MemberProfileService
{
    public const SECTIONS = [
        'personal' => ['title', 'full_name', 'date_of_birth'],
        'contact'  => ['email', 'email_verified', 'phone', 'phone_verified'],
        'identity' => ['aadhaar_number', 'aadhaar_doc', 'pan_number', 'pan_doc'],
        'bank'     => ['bank_account', 'bank_ifsc', 'bank_name', 'branch_name', 'account_type'],
        'location' => ['latitude', 'longitude', 'city', 'state', 'pincode', 'location_consent'],
        'terms'    => ['accept_terms', 'accept_agreement', 'accept_code_of_conduct'],
    ];
    private const NO_EDIT_STATUS = ['rejected', 'withdrawn', 'under_review'];

    // ------------------------------------------------------------------ lookup

    public static function findUser(string $ba): ?User
    {
        $base = Identifiers::baseBa($ba);
        if (!$base) return null;
        $rows = User::query()->useWritePdo()->where('account_type', 'distributor')
            ->whereIn(DB::raw('UPPER(TRIM(distributor_id))'), [$base, $base . '-001'])->limit(2)->get();
        return $rows->count() === 1 ? $rows->first() : null;
    }

    public static function profile(User $u, bool $lock = false): ?DistributorProfile
    {
        $q = DistributorProfile::query()->useWritePdo()->where('user_id', $u->id);
        return ($lock ? $q->lockForUpdate() : $q)->first();
    }

    /** Null when the member may use the portal; otherwise the reason code. */
    public static function blockedReason(User $u, ?DistributorProfile $p): ?string
    {
        if (!$u->is_active || in_array($u->distributor_status, ['suspended', 'withdrawn', 'closed'], true)) return 'ACCOUNT_RESTRICTED';
        if ($p && (in_array($p->application_status, self::NO_EDIT_STATUS, true) || $p->kyc_status === 'rejected' || $p->withdrawn_at)) return 'PROFILE_LOCKED';
        $tables = config('member_profile.block_pending_review', true)
            ? ['registration_pending_applications', 'registration_manual_kyc_reviews', 'rejected_users']
            : ['rejected_users'];
        foreach ($tables as $t) {
            if (Schema::hasTable($t) && Schema::hasColumn($t, 'user_id') && DB::table($t)->useWritePdo()->where('user_id', $u->id)->exists()) return 'REVIEW_IN_PROGRESS';
        }
        return null;
    }

    // ------------------------------------------------------------------- state

    public static function filled(string $key, User $u, ?DistributorProfile $p): bool
    {
        $b = fn($v) => !Identifiers::blank($v);
        return match ($key) {
            'title'            => $b($p?->title),
            'full_name'        => $b($u->full_name),
            'date_of_birth'    => $b($u->date_of_birth),
            'email'            => $b($u->email),
            'email_verified'   => $b($u->email) && $b($u->email_verified_at),
            'phone'            => $b($u->phone),
            'phone_verified'   => $b($u->phone) && (bool) $u->phone_verified && $b($u->phone_verified_at),
            'aadhaar_number'   => $b($p?->encrypted_aadhaar) || $b($u->complete_aadhar_card) || $b($p?->aadhaar_hash),
            'pan_number'       => $b($p?->encrypted_pan) || $b($u->complete_pan_card) || $b($p?->pan_hash),
            'aadhaar_doc'      => $b($u->adhar_doc) || (bool) $p?->aadhaar_verified,
            'pan_doc'          => $b($u->pan_doc) || (bool) $p?->pan_verified,
            'bank_account'     => $b($p?->encrypted_bank_account) || $b($p?->complete_bank_account),
            'bank_ifsc'        => $b($p?->bank_ifsc),
            'bank_name'        => $b($p?->bank_name),
            'branch_name'      => $b($p?->branch_name),
            'account_type'     => $b($p?->account_type),
            'latitude'         => $b($p?->latitude),
            'longitude'        => $b($p?->longitude),
            'city'             => $b($p?->city),
            'state'            => $b($p?->state),
            'pincode'          => $b($p?->pincode),
            'location_consent' => (bool) $p?->location_consent,
            'accept_terms'     => (bool) $u->accept_terms,
            'accept_agreement' => (bool) $u->accept_agreement,
            'accept_code_of_conduct' => (bool) $u->accept_code_of_conduct,
        };
    }

    private static function display(string $key, User $u, ?DistributorProfile $p): mixed
    {
        return match ($key) {
            'title' => $p?->title, 'full_name' => $u->full_name,
            'date_of_birth' => $u->date_of_birth ? \Carbon\Carbon::parse($u->date_of_birth)->format('Y-m-d') : null,
            'email' => Identifiers::maskEmail($u->email), 'phone' => Identifiers::maskPhone($u->phone),
            'aadhaar_number' => Identifiers::maskLast4($u->aadhaar_last4, 'XXXX XXXX ') ?? 'on file',
            'pan_number' => Identifiers::maskLast4($u->pan_last4, 'XXXXXX') ?? 'on file',
            'aadhaar_doc' => $u->adhar_doc ? 'uploaded' : ($p?->aadhaar_verified ? 'verified earlier' : null),
            'pan_doc' => $u->pan_doc ? 'uploaded' : ($p?->pan_verified ? 'verified earlier' : null),
            'bank_account' => Identifiers::maskLast4($u->account_last4, '******') ?? 'on file',
            'bank_ifsc' => $p?->bank_ifsc, 'bank_name' => $p?->bank_name, 'branch_name' => $p?->branch_name, 'account_type' => $p?->account_type,
            'latitude' => $p?->latitude, 'longitude' => $p?->longitude, 'city' => $p?->city, 'state' => $p?->state, 'pincode' => $p?->pincode,
            default => null,
        };
    }

    public static function state(User $u, ?DistributorProfile $p = null): array
    {
        $p ??= self::profile($u);
        $blocked = self::blockedReason($u, $p);
        $sections = [];
        $missing = [];
        foreach (self::SECTIONS as $name => $keys) {
            foreach ($keys as $k) {
                $f = self::filled($k, $u, $p);
                $virtual = in_array($k, ['email_verified', 'phone_verified'], true); // changed only via contact OTP
                $sections[$name][$k] = [
                    'filled' => $f,
                    'editable' => !$f && !$blocked && !$virtual,
                    'value' => $f ? self::display($k, $u, $p) : null,
                ];
                if (!$f) $missing[] = $k;
            }
        }
        $profileMissing = array_values(array_diff($missing, self::SECTIONS['terms']));
        return [
            'ba_id' => $u->distributor_id,
            'blocked' => $blocked,
            'application_status' => $p?->application_status ?? 'draft',
            'kyc_status' => $p?->kyc_status ?? 'pending',
            'sections' => $sections,
            'missing' => $missing,
            'profile_complete' => $profileMissing === [],
            'terms_pending' => array_values(array_intersect($missing, self::SECTIONS['terms'])),
        ];
    }

    // ------------------------------------------------------------- write helper

    /**
     * Writes only the columns that are still blank, under a row lock.
     * @return array{written:string[],locked:string[]}
     */
    private static function fillBlank(string $table, int $rowId, array $values, string $idCol = 'id', array $zeroIsBlank = []): array
    {
        $row = DB::table($table)->useWritePdo()->where($idCol, $rowId)->lockForUpdate()->first();
        if (!$row) throw new MemberProfileException('NOT_FOUND', 404);
        $write = [];
        $locked = [];
        foreach ($values as $col => $val) {
            $cur = $row->$col ?? null;
            $blank = Identifiers::blank($cur) || (in_array($col, $zeroIsBlank, true) && (int) $cur === 0);
            $blank ? $write[$col] = $val : $locked[] = $col;
        }
        if ($write) DB::table($table)->where($idCol, $rowId)->update($write + ['updated_at' => now()]);
        return ['written' => array_keys($write), 'locked' => $locked];
    }

    private static function ensureProfile(User $u): DistributorProfile
    {
        if (!self::profile($u)) {
            DB::table('distributor_profiles')->insert(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        return self::profile($u);
    }

    private static function audit(User $u, array $written, ?string $ip = null): void
    {
        if (!$written) return;
        DB::table('audit_logs')->insert(['user_id' => null, 'action' => 'member_profile_update', 'module' => 'members',
            'old_values' => null, 'new_values' => json_encode(['user_id' => $u->id, 'fields' => array_values($written), 'via' => 'member_portal']),
            'ip_address' => $ip, 'created_at' => now()]);
    }

    private static function requireEditable(User $u, ?DistributorProfile $p): void
    {
        if ($r = self::blockedReason($u, $p)) throw new MemberProfileException($r, 403);
    }

    // ---------------------------------------------------------------- sections

    public function savePersonal(User $u, array $in, ?string $ip): array
    {
        self::requireEditable($u, self::profile($u));
        $p = self::ensureProfile($u);
        return DB::transaction(function () use ($u, $p, $in, $ip) {
            $a = self::fillBlank('users', $u->id, array_filter([
                'full_name' => isset($in['full_name']) ? trim($in['full_name']) : null,
                'date_of_birth' => $in['date_of_birth'] ?? null,
            ], fn($v) => $v !== null));
            $b = self::fillBlank('distributor_profiles', $p->id, array_filter([
                'title' => $in['title'] ?? null,
                'type_of_entity' => 'individual',
            ], fn($v) => $v !== null));
            $written = array_diff(array_merge($a['written'], $b['written']), ['type_of_entity']);
            self::audit($u, $written, $ip);
            return ['written' => array_values($written), 'locked' => array_merge($a['locked'], array_diff($b['locked'], ['type_of_entity']))];
        });
    }

    public function saveLocation(User $u, array $in, ?string $ip): array
    {
        self::requireEditable($u, self::profile($u));
        $p = self::ensureProfile($u);
        return DB::transaction(function () use ($u, $p, $in, $ip) {
            $r = self::fillBlank('distributor_profiles', $p->id, [
                'latitude' => round((float) $in['latitude'], 8), 'longitude' => round((float) $in['longitude'], 8),
                'city' => trim($in['city']), 'state' => trim($in['state']), 'pincode' => $in['pincode'],
                'location_consent' => 1, 'location_consent_at' => now(),
            ], 'id', ['location_consent']);
            if (in_array('location_consent', $r['written'], true)) {
                DB::table('users')->where('id', $u->id)->update(['location_consent_given' => 1, 'updated_at' => now()]);
            }
            self::audit($u, $r['written'], $ip);
            return $r;
        });
    }

    public function saveBank(User $u, array $in, ?string $ip): array
    {
        $ifsc = Identifiers::ifsc($in['ifsc'] ?? null);
        $account = Identifiers::account($in['account'] ?? null);
        if (!$ifsc) throw new MemberProfileException('INVALID_BANK', 422);
        $p0 = self::profile($u);
        self::requireEditable($u, $p0);
        if ($p0 && self::filled('bank_account', $u, $p0)) {
            // Account number already on file: never replaced. Other blank bank fields may still be filled.
            $account = null;
        } elseif (!$account) {
            throw new MemberProfileException('INVALID_BANK', 422);
        }
        $held = [];
        try {
            if ($account) {
                DuplicateGuard::lock('bank:' . $account, $held);
                DuplicateGuard::lock('user:' . $u->id, $held);
                DuplicateGuard::bank($ifsc, $account, $u->id);
            }
            $p = self::ensureProfile($u);
            return DB::transaction(function () use ($u, $p, $in, $ifsc, $account, $ip) {
                $vals = ['bank_name' => trim($in['bank_name']), 'branch_name' => trim($in['branch_name']),
                    'account_type' => $in['account_type'], 'bank_holder_name' => $u->full_name];
                if ($account) {
                    $vals = ['encrypted_bank_account' => encrypt($account), 'bank_ifsc' => $ifsc] + $vals;
                } else {
                    $vals = ['bank_ifsc' => $ifsc] + $vals;
                }
                $r = self::fillBlank('distributor_profiles', $p->id, $vals);
                if ($account && in_array('encrypted_bank_account', $r['written'], true)) {
                    DB::table('users')->where('id', $u->id)->whereNull('account_last4')->update(['account_last4' => substr($account, -4)]);
                }
                self::audit($u, $r['written'], $ip);
                return $r;
            });
        } finally {
            DuplicateGuard::release($held);
        }
    }

    /** @param array{aadhaar_number?:?string,pan_number?:?string} $in  @param array<string,UploadedFile> $files */
    public function saveIdentity(User $u, array $in, array $files, ?string $ip): array
    {
        $p0 = self::profile($u);
        self::requireEditable($u, $p0);
        $plan = [];
        foreach (['aadhaar', 'pan'] as $type) {
            $raw = $in[$type . '_number'] ?? null;
            if (Identifiers::blank($raw) || ($p0 && self::filled($type . '_number', $u, $p0))) continue;
            $val = $type === 'aadhaar' ? Identifiers::aadhaar($raw) : Identifiers::pan($raw);
            if (!$val) throw new MemberProfileException('INVALID_' . strtoupper($type), 422);
            $plan[$type] = $val;
        }
        $held = [];
        $newFiles = [];
        $ok = false;
        $disk = Storage::disk(config('member_profile.doc_disk', 'local'));
        try {
            foreach ($plan as $type => $val) {
                DuplicateGuard::lock($type . ':' . $val, $held);
            }
            DuplicateGuard::lock('user:' . $u->id, $held);
            foreach ($plan as $type => $val) {
                DuplicateGuard::kyc($type, $val, $u->id);
            }
            $p = self::ensureProfile($u);
            $docCols = [];
            foreach (['aadhaar' => 'adhar_doc', 'pan' => 'pan_doc'] as $type => $col) {
                $f = $files[$type . '_doc'] ?? null;
                if ($f instanceof UploadedFile && Identifiers::blank($u->$col)) {
                    $ext = match ($f->getMimeType()) { 'image/png' => 'png', 'application/pdf' => 'pdf', default => 'jpg' };
                    $docCols[$col] = $disk->putFileAs('member_docs/' . $u->id, $f, $type . '_' . Str::random(32) . '.' . $ext);
                    $newFiles[] = $docCols[$col];
                }
            }
            $res = DB::transaction(function () use ($u, $p, $plan, $docCols, $ip) {
                $profileVals = [];
                $userVals = [];
                if (isset($plan['aadhaar'])) {
                    $this->assertOwnHash('aadhaar', $plan['aadhaar'], $u, $p);
                    $profileVals += ['encrypted_aadhaar' => encrypt($plan['aadhaar']), 'aadhaar_hash' => Identifiers::localHash('aadhaar', $plan['aadhaar']), 'aadhaar_consent' => 1];
                    $userVals['aadhaar_last4'] = substr($plan['aadhaar'], -4);
                }
                if (isset($plan['pan'])) {
                    $this->assertOwnHash('pan', $plan['pan'], $u, $p);
                    $profileVals += ['encrypted_pan' => encrypt($plan['pan']), 'pan_hash' => Identifiers::localHash('pan', $plan['pan'])];
                    $userVals['pan_last4'] = substr($plan['pan'], -4);
                }
                $a = $profileVals ? self::fillBlank('distributor_profiles', $p->id, $profileVals, 'id', ['aadhaar_consent']) : ['written' => [], 'locked' => []];
                $b = ($userVals + $docCols) ? self::fillBlank('users', $u->id, $userVals + $docCols) : ['written' => [], 'locked' => []];
                $written = array_values(array_diff(array_merge($a['written'], $b['written']), ['aadhaar_hash', 'pan_hash', 'aadhaar_consent']));
                self::audit($u, $written, $ip);
                return ['written' => $written, 'locked' => array_merge($a['locked'], $b['locked'])];
            });
            $ok = true;
            foreach ($docCols as $col => $path) {   // a doc that lost a race to another request is removed
                if (in_array($col, $res['locked'], true)) $disk->delete($path);
            }
            return $res;
        } finally {
            if (!$ok) foreach ($newFiles as $orphan) $disk->delete($orphan);
            DuplicateGuard::release($held);
        }
    }

    /** A hash already on file for this member must match what they now enter. */
    private function assertOwnHash(string $type, string $val, User $u, DistributorProfile $p): void
    {
        $existing = strtolower(trim((string) $p->getRawOriginal($type . '_hash')));
        if ($existing !== '') {
            if (!preg_match('/^[a-f0-9]{64}$/D', $existing)) throw new MemberProfileException('REVIEW_REQUIRED', 409);
            if (!in_array($existing, Identifiers::hashCandidates($type, $val), true)) throw new MemberProfileException('OWN_' . strtoupper($type) . '_MISMATCH', 422);
        }
        $last4 = $type === 'aadhaar' ? $u->aadhaar_last4 : $u->pan_last4;
        if (!Identifiers::blank($last4) && (string) $last4 !== substr($val, -4)) throw new MemberProfileException('OWN_' . strtoupper($type) . '_MISMATCH', 422);
    }

    // ----------------------------------------------------------------- contact

    /** Used after the member proved the contact with an OTP. Fills a blank value or marks the on-file value verified. */
    public function applyVerifiedContact(User $u, string $field, string $value, ?string $ip): array
    {
        $held = [];
        try {
            DuplicateGuard::lock($field . ':' . $value, $held);
            DuplicateGuard::lock('user:' . $u->id, $held);
            DuplicateGuard::contact($field, $value, $u->id);
            return DB::transaction(function () use ($u, $field, $value, $ip) {
                $row = DB::table('users')->useWritePdo()->where('id', $u->id)->lockForUpdate()->first();
                $cur = $row->$field;
                $same = !Identifiers::blank($cur) && ($field === 'phone'
                    ? Identifiers::phone($cur) === $value : RegistrationContact::emailKey($cur) === $value);
                if (!Identifiers::blank($cur) && !$same) throw new MemberProfileException('FIELD_ALREADY_SET', 409);
                $upd = Identifiers::blank($cur) ? [$field => $value] : [];
                $upd += $field === 'phone' ? ['phone_verified' => 1, 'phone_verified_at' => $row->phone_verified_at ?? now()]
                                           : ['email_verified_at' => $row->email_verified_at ?? now()];
                DB::table('users')->where('id', $u->id)->update($upd + ['updated_at' => now()]);
                self::audit($u, [$field], $ip);
                return ['written' => array_keys($upd)];
            });
        } finally {
            DuplicateGuard::release($held);
        }
    }

    // ------------------------------------------------------------------ submit

    public function submit(User $u, array $in, ?string $ip): array
    {
        $held = [];
        try {
            DuplicateGuard::lock('user:' . $u->id, $held);
            return DB::transaction(function () use ($u, $in, $ip) {
                $user = User::query()->useWritePdo()->whereKey($u->id)->lockForUpdate()->firstOrFail();
                $p = self::profile($user, true) ?? throw new MemberProfileException('PROFILE_INCOMPLETE', 422, ['missing' => ['profile']]);
                self::requireEditable($user, $p);
                $st = self::state($user, $p);
                $missing = array_values(array_diff($st['missing'], self::SECTIONS['terms']));
                if ($missing) throw new MemberProfileException('PROFILE_INCOMPLETE', 422, ['missing' => $missing]);

                $now = now();
                DB::table('users')->where('id', $user->id)->update([
                    'accept_terms' => 1, 'accept_agreement' => 1, 'accept_code_of_conduct' => 1, 'terms_condition' => 1,
                    'location_consent_given' => 1, 'updated_at' => $now]);
                $pv = ['registration_completed' => 1, 'terms_accepted_at' => $p->terms_accepted_at ?? $now, 'updated_at' => $now];
                if (in_array($p->application_status, ['draft', 'returned'], true)) {
                    $pv += ['application_status' => 'submitted', 'submitted_at' => $now];
                }
                $verified = false;
                if (config('member_profile.verify_on_upload', true) && !Identifiers::blank($user->adhar_doc) && !Identifiers::blank($user->pan_doc)
                    && self::filled('aadhaar_number', $user, $p) && self::filled('pan_number', $user, $p)) {
                    $pv += ['aadhaar_verified' => 1, 'pan_verified' => 1,
                        'aadhaar_verified_at' => $p->aadhaar_verified_at ?? $now, 'pan_verified_at' => $p->pan_verified_at ?? $now];
                    if ($p->kyc_status !== 'verified') $pv += ['kyc_status' => 'verified', 'kyc_status_updated_at' => $now];
                    $verified = true;
                }
                DB::table('distributor_profiles')->where('id', $p->id)->update($pv);
                foreach (['terms', 'agreement', 'code_of_conduct', 'location'] as $kind) {
                    DB::table('consent_records')->insert(['user_id' => $user->id, 'consent_type' => 'member_profile:v1:' . $kind,
                        'is_agreed' => 1, 'status' => 'active', 'ip_address' => $ip, 'agreed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                }
                self::audit($user, array_merge(['terms', 'submit'], $verified ? ['kyc_status'] : []), $ip);
                return ['submitted' => true, 'kyc_marked_verified' => $verified,
                    'application_status' => $pv['application_status'] ?? $p->application_status];
            });
        } finally {
            DuplicateGuard::release($held);
        }
    }
}
