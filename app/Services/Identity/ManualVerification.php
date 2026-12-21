<?php

namespace App\Services\Identity;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only verification of independently signed manual-review evidence.
 * This is NOT a registration approval, KYC claim writer or login authorization.
 * Requires an independently controlled, trusted evidence issuer.
 */
final class ManualVerification
{
    private const CHECKS = [
        'aadhaar_authenticity', 'aadhaar_ownership', 'pan_validity',
        'pan_ownership', 'name_dob_match', 'bank_ownership', 'location_eligibility',
    ];

    private static function requireReviewPermission(Admin $admin): void
    {
        abort_unless($admin->hasPermission((string) config('digilocker.approval_permission', 'kyc.approve')), 403);
    }

    /** A legacy BA may resubmit documents, never inherit verification from flags alone. */
    public const LEGACY_REUPLOAD_SCOPE = 'existing_ba_legacy_identity_match';
    public const LEGACY_RECONCILIATION_SCOPE = 'existing_ba_legacy_reconcile';

    public static function isLegacyReuploadScope(?string $scope): bool
    {
        return in_array($scope, [self::LEGACY_REUPLOAD_SCOPE, self::LEGACY_RECONCILIATION_SCOPE], true);
    }


    public static function legacyBaReuploadEligible(User $u): bool
    {
        if (config('registration_kyc.mode') !== 'manual_review' ||
            $u->account_type !== 'distributor' || !$u->is_active || $u->is_registered ||
            !in_array((int) $u->registration_step, [2, 3, 4, 5, 6, 7], true) ||
            !$u->phone_verified || !$u->phone_verified_at || !$u->email_verified_at ||
            empty($u->phone) || empty($u->email) || empty($u->full_name) ||
            in_array($u->distributor_status, ['suspended', 'withdrawn', 'closed', 'rejected', 'blocked'], true)) {
            return false;
        }
        $ba = preg_replace('/-001$/', '', strtoupper(trim((string) $u->distributor_id)));
        if (!preg_match('/^[A-Z0-9]+$/D', $ba) || !config('app.key')) return false;
        $state = DB::table('ignite_registration_states')->useWritePdo()->where('user_id', $u->id)->first();
        $identity = hash_hmac('sha256', json_encode([
            'user_id' => (int) $u->id,
            'phone' => trim((string) $u->phone),
            'email' => strtolower(trim((string) $u->email)),
            'full_name' => mb_strtoupper(trim((string) $u->full_name), 'UTF-8'),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (string) config('app.key'));
        if (!$state || (string) $state->approved_ba_id !== $ba ||
            !hash_equals((string) $state->approved_identity_hash, $identity) ||
            !empty($state->issued_ba_id) || in_array($state->attempt_status, ['pending', 'issued'], true)) return false;
        $aliases = [$ba, $ba . '-001'];
        if (DB::table('users')->useWritePdo()->where('id', '<>', $u->id)
                ->whereIn(DB::raw('UPPER(TRIM(distributor_id))'), $aliases)->exists() ||
            DB::table('ignite_registration_states')->useWritePdo()->where('user_id', '<>', $u->id)
                ->where(function ($q) use ($aliases) {
                    $q->whereIn(DB::raw('UPPER(TRIM(approved_ba_id))'), $aliases)
                      ->orWhereIn(DB::raw('UPPER(TRIM(issued_ba_id))'), $aliases);
                })->exists()) return false;
        $profiles = \App\Models\DistributorProfile::query()->useWritePdo()->where('user_id', $u->id)->limit(2)->get();
        if ($profiles->count() !== 1) return false;
        $p = $profiles->first();
        return (bool) $p->aadhaar_verified && (bool) $p->pan_verified && !$p->bank_verified &&
            empty($p->getRawOriginal('encrypted_bank_account')) && empty($p->getRawOriginal('complete_bank_account')) &&
            !in_array($p->application_status, ['rejected', 'returned'], true) &&
            preg_match('/^[a-f0-9]{64}$/iD', trim((string) $p->getRawOriginal('aadhaar_hash'))) &&
            preg_match('/^[a-f0-9]{64}$/iD', trim((string) $p->getRawOriginal('pan_hash'))) &&
            !DB::table('idk_kyc_claims')->useWritePdo()->where('user_id', $u->id)->exists() &&
            !DB::table('idk_kyc_evidence')->useWritePdo()->where('user_id', $u->id)->exists() &&
            VerifiedKyc::manualEvidence($u) === null;
    }

    /** Configuration readiness only; never attests to a person's identity. */
    public static function configurationReady(): bool
    {
        $issuer = config('manual_verification.issuer');
        $audience = config('manual_verification.audience');
        $encoded = config('manual_verification.public_key');
        if (!function_exists('sodium_crypto_sign_verify_detached') ||
            !is_string($issuer) || trim($issuer) === '' ||
            !is_string($audience) || trim($audience) === '' ||
            !is_string($encoded)) {
            return false;
        }
        $key = base64_decode($encoded, true);
        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['manual_verification' => [$message]]);
    }

    /** Internal reference for binding independent evidence to the precise submitted draft. */
    public function applicationReference(int $userId, Admin $admin): string
    {
        self::requireReviewPermission($admin);

        return DB::transaction(fn (): string => $this->lockedApplicationReference($userId));
    }

    /** Admin-only document review. This reference cannot authorize signed enrollment. */
    public function documentApplicationReference(int $userId, Admin $admin): string
    {
        self::requireReviewPermission($admin);
        return DB::transaction(fn (): string => $this->lockedApplicationReference($userId, true));
    }

    /** Internal read-only status; caller must authenticate the draft owner first. */
    public function documentReviewStatusForDraft(User $user): string
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('registration_manual_document_decisions')) {
            return 'unavailable';
        }
        try {
            return DB::transaction(function () use ($user): string {
                $userId = (int) $user->getKey();
                $ref = $this->lockedApplicationReference($userId);
                $rows = DB::table('registration_manual_document_decisions')->useWritePdo()
                    ->where('user_id', $userId)->where('application_ref', $ref)
                    ->whereIn('document', ['aadhaar', 'pan', 'bank'])
                    ->pluck('decision', 'document');
                foreach (['aadhaar', 'pan', 'bank'] as $document) {
                    if ($rows->get($document) === 'rejected') return 'rejected';
                }
                foreach (['aadhaar', 'pan', 'bank'] as $document) {
                    if ($rows->get($document) !== 'accepted') return 'pending';
                }
                return 'accepted';
            });
        } catch (ValidationException $e) {
            return 'review_required';
        }
    }

    /** Shared application binding; must run inside an existing transaction. */
    // private function lockedApplicationReference(int $userId): string
    // {
    //     if (DB::connection()->transactionLevel() < 1) {
    //         self::fail('Application reference requires a transaction.');
    //     }
    //     $u = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
    //     if ($u->account_type !== 'distributor' || !$u->is_active || $u->is_registered
    //         || !in_array((int) $u->registration_step, [2, 3, 4, 5, 6, 7], true) || !empty($u->distributor_id)
    //         || !$u->phone_verified || !$u->email_verified_at || !$u->phone_verified_at) {
    //         self::fail('Application is not eligible for pre-registration review.');
    //     }
    //     $r = DB::table('registration_manual_kyc_reviews')->where('user_id', $userId)->lockForUpdate()->first();
    //     $d = DB::table('registration_manual_application_details')->where('user_id', $userId)->lockForUpdate()->first();
    //     $receipt = DB::table('registration_pending_applications')->where('user_id', $userId)->lockForUpdate()->first();
    //     if (!$r || !$d || !$receipt || $r->state !== 'pending_review'
    //         || !$r->expires_at || \Illuminate\Support\Carbon::parse($r->expires_at)->lte(now())
    //         || !$r->consented_at || !$r->aadhaar_duplicate_checked_at || !$r->pan_duplicate_checked_at
    //         || !$d->bank_duplicate_checked_at || !$d->location_saved_at || !$d->submitted_at
    //         || !$receipt->submitted_at || $receipt->acknowledgement_version !== 'pending-application-v2') {
    //         self::fail('Submitted application is incomplete, expired or no longer pending.');
    //     }
    //     foreach ([$r->encrypted_pan, $r->masked_aadhaar_photo, $r->pan_photo, $d->bank_payload, $d->location_payload] as $value) {
    //         if (!is_string($value) || trim($value) === '') self::fail('Application evidence is missing.');
    //     }
    //     if (!preg_match('/^[0-9]{4}$/D', (string) $r->aadhaar_last4)
    //         || !preg_match('/^[a-f0-9]{64}$/D', (string) $d->bank_fingerprint)) {
    //         self::fail('Application evidence is inconsistent.');
    //     }
    //     // Existing verified identity must not be replaced through manual review.
    //     $p = VerifiedKyc::profile($u);
    //     if ($p->aadhaar_verified || $p->pan_verified || $p->bank_verified
    //         || !empty($p->getRawOriginal('encrypted_aadhaar'))
    //         || !empty($p->getRawOriginal('encrypted_pan'))
    //         || !empty($p->getRawOriginal('encrypted_bank_account'))
    //         || !empty($p->getRawOriginal('complete_bank_account'))
    //         || !empty($p->getRawOriginal('aadhaar_hash'))
    //         || !empty($p->getRawOriginal('pan_hash'))
    //         || !empty($u->complete_aadhar_card) || !empty($u->complete_pan_card)
    //         || DB::table('idk_kyc_claims')->where('user_id', $userId)->exists()
    //         || DB::table('idk_kyc_evidence')->where('user_id', $userId)->exists()) {
    //         self::fail('Existing identity requires separate ownership review.');
    //     }
    //     // HMAC reference only. Do not expose raw PAN, document photos or bank data.
    //     $reference = VerifiedKyc::fingerprint('manual-application-v1', json_encode([
    //         $userId, VerifiedKyc::personal($u), (string) $u->email, (string) $u->phone,
    //         (string) $u->email_verified_at, (string) $u->phone_verified_at,
    //         (string) $u->sponsor_id, (string) $u->placement_leg,
    //         (string) $r->aadhaar_last4, hash('sha256', $r->encrypted_pan),
    //         hash('sha256', $r->masked_aadhaar_photo), hash('sha256', $r->pan_photo),
    //         hash('sha256', (string) ($r->applicant_photo ?? '')),
    //         (string) $r->consented_at, (string) $r->expires_at,
    //         (string) $r->aadhaar_duplicate_checked_at, (string) $r->pan_duplicate_checked_at,
    //         hash('sha256', $d->bank_payload), (string) $d->bank_fingerprint,
    //         hash('sha256', $d->location_payload), (string) $d->bank_duplicate_checked_at,
    //         (string) $d->location_saved_at, (string) $d->submitted_at,
    //         (string) $receipt->submitted_at, (string) $receipt->acknowledgement_version,
    //     ], JSON_THROW_ON_ERROR));

    //     // Advanced review steps must be backed by decisions for this exact draft.
    //     if ((int) $u->manual_review_step > 2 || !empty($u->manual_review_application_ref)) {
    //         $decisions = DB::table('registration_manual_document_decisions')
    //             ->where('user_id', $userId)->where('application_ref', $reference)
    //             ->whereIn('document', ['aadhaar', 'pan', 'bank'])
    //             ->lockForUpdate()->get(['document', 'decision'])->pluck('decision', 'document');
    //         $aadhaar = $decisions->get('aadhaar') === 'accepted';
    //         $pan = $decisions->get('pan') === 'accepted';
    //         $bank = $decisions->get('bank') === 'accepted';
    //         $expectedStep = match (true) {
    //             $aadhaar && $pan && $bank => 5,
    //             $aadhaar && $pan => 4,
    //             $aadhaar => 3,
    //             default => 2,
    //         };
    //         if (!hash_equals($reference, (string) $u->manual_review_application_ref)
    //             || (int) $u->manual_review_step !== $expectedStep) {
    //             self::fail('Manual review progress requires reconciliation.');
    //         }
    //     }
    //     return $reference;
    // }
    
    private function lockedApplicationReference(int $userId, bool $documentReviewOnly = false): string
{
    if (DB::connection()->transactionLevel() < 1) {
        self::fail('Application reference requires a transaction.');
    }

    $u = User::query()
        ->whereKey($userId)
        ->lockForUpdate()
        ->firstOrFail();

    // Only the authenticated admin document endpoints may request this scope.
    $registeredDocumentReview = $documentReviewOnly && (bool) $u->is_registered;
    if ($registeredDocumentReview && (
        config('registration_kyc.mode') !== 'manual_review'
        || (int) $u->registration_step !== 7
        || trim((string) $u->distributor_id) === ''
        || !in_array($u->distributor_status, ['active', 'pending'], true)
    )) {
        self::fail('Registered application requires reconciliation before document review.');
    }

    /*
    |--------------------------------------------------------------------------
    | Basic account eligibility
    |--------------------------------------------------------------------------
    */

    if (
        $u->account_type !== 'distributor'
        || !$u->is_active
        || ($u->is_registered && !$registeredDocumentReview)
        || !in_array((int) $u->registration_step, [2, 7], true)
        || !$u->phone_verified
        || !$u->email_verified_at
        || !$u->phone_verified_at
        || in_array($u->distributor_status, [
            'suspended',
            'withdrawn',
            'closed',
            'rejected',
            'blocked',
        ], true)
    ) {
        self::fail(
            'Application is not eligible for pre-registration review.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fetch submitted manual application
    |--------------------------------------------------------------------------
    */

    $r = DB::table('registration_manual_kyc_reviews')
        ->where('user_id', $userId)
        ->lockForUpdate()
        ->first();

    $d = DB::table('registration_manual_application_details')
        ->where('user_id', $userId)
        ->lockForUpdate()
        ->first();

    $receipt = DB::table('registration_pending_applications')
        ->where('user_id', $userId)
        ->lockForUpdate()
        ->first();

    if (
        !$r
        || !$d
        || !$receipt
        || $r->state !== 'pending_review'
        || !$r->expires_at
        || \Illuminate\Support\Carbon::parse($r->expires_at)->lte(now())
        || !$r->consented_at
        || !$r->aadhaar_duplicate_checked_at
        || !$r->pan_duplicate_checked_at
        || !$d->bank_duplicate_checked_at
        || !$d->location_saved_at
        || !$d->submitted_at
        || !$receipt->submitted_at
        || $receipt->acknowledgement_version !== 'pending-application-v2'
    ) {
        self::fail(
            'Submitted application is incomplete, expired or no longer pending.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | NEW: Validate already assigned provisional BA
    |--------------------------------------------------------------------------
    */

    $baId = trim((string) $u->distributor_id);
    $legacyReupload = self::isLegacyReuploadScope($r->check_scope) && self::legacyBaReuploadEligible($u);
    if (self::isLegacyReuploadScope($r->check_scope) && !$legacyReupload) {
        self::fail('Existing BA ownership or legacy identity has changed.');
    }
    if ($legacyReupload && ((int) $u->registration_step !== 7 ||
        !$u->accept_terms || !$u->accept_agreement || !$u->accept_code_of_conduct)) {
        self::fail('Complete the existing BA application and agreements first.');
    }

    if ($baId !== '' && !$legacyReupload) {

        if (
            (int) $u->registration_step !== 7
            || empty($receipt->ignite_provision_requested_at)
        ) {
            self::fail(
                'Existing BA requires ownership reconciliation.'
            );
        }

        $this->assertIssuedBaOwnership($u, $baId);
    }

    /*
    |--------------------------------------------------------------------------
    | Existing application evidence validation
    |--------------------------------------------------------------------------
    */

    foreach ([
        $r->encrypted_pan,
        $r->masked_aadhaar_photo,
        $r->pan_photo,
        $d->bank_payload,
        $d->location_payload,
    ] as $value) {

        if (!is_string($value) || trim($value) === '') {
            self::fail('Application evidence is missing.');
        }
    }

    if (
        !preg_match('/^[0-9]{4}$/D', (string) $r->aadhaar_last4)
        || !preg_match('/^[a-f0-9]{64}$/D', (string) $d->bank_fingerprint)
    ) {
        self::fail('Application evidence is inconsistent.');
    }

    /*
    |--------------------------------------------------------------------------
    | Preserve existing identity protection
    |--------------------------------------------------------------------------
    */

    $p = VerifiedKyc::profile($u);

    if ($registeredDocumentReview && (
        $p->kyc_status !== 'pending'
        || !in_array($p->application_status, ['draft', 'submitted', 'under_review'], true)
        || VerifiedKyc::manualEvidence($u) !== null
    )) {
        self::fail('Registered profile requires a different authorized review workflow.');
    }

    if (!$legacyReupload && (
        $p->aadhaar_verified
        || $p->pan_verified
        || $p->bank_verified
        || !empty($p->getRawOriginal('encrypted_aadhaar'))
        || !empty($p->getRawOriginal('encrypted_pan'))
        || !empty($p->getRawOriginal('encrypted_bank_account'))
        || !empty($p->getRawOriginal('complete_bank_account'))
        || !empty($p->getRawOriginal('aadhaar_hash'))
        || !empty($p->getRawOriginal('pan_hash'))
        || !empty($u->complete_aadhar_card)
        || !empty($u->complete_pan_card)
        || DB::table('idk_kyc_claims')
            ->where('user_id', $userId)->exists()
        || DB::table('idk_kyc_evidence')
            ->where('user_id', $userId)->exists()
    )) {
        self::fail(
            'Existing identity requires separate ownership review.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Preserve existing application fingerprint
    |--------------------------------------------------------------------------
    */

    $reference = VerifiedKyc::fingerprint(
        'manual-application-v1',
        json_encode([
            $userId,
            VerifiedKyc::personal($u),
            (string) $u->email,
            (string) $u->phone,
            (string) $u->email_verified_at,
            (string) $u->phone_verified_at,
            (string) $u->sponsor_id,
            (string) $u->placement_leg,
            (string) $r->aadhaar_last4,
            hash('sha256', $r->encrypted_pan),
            hash('sha256', $r->masked_aadhaar_photo),
            hash('sha256', $r->pan_photo),
            hash('sha256', (string) ($r->applicant_photo ?? '')),
            (string) $r->consented_at,
            (string) $r->expires_at,
            (string) $r->aadhaar_duplicate_checked_at,
            (string) $r->pan_duplicate_checked_at,
            hash('sha256', $d->bank_payload),
            (string) $d->bank_fingerprint,
            hash('sha256', $d->location_payload),
            (string) $d->bank_duplicate_checked_at,
            (string) $d->location_saved_at,
            (string) $d->submitted_at,
            (string) $receipt->submitted_at,
            (string) $receipt->acknowledgement_version,
        ], JSON_THROW_ON_ERROR)
    );

    if ($legacyReupload) {
        // Bind independent evidence to this BA, the preserved legacy hashes and the exact submitted draft.
        return VerifiedKyc::fingerprint(
            $r->check_scope === self::LEGACY_RECONCILIATION_SCOPE
                ? 'manual-legacy-ba-reconciliation-v1' : 'manual-legacy-ba-reupload-v1', json_encode([
            $reference, $userId, $baId,
            (string) $p->getRawOriginal('aadhaar_hash'), (string) $p->getRawOriginal('pan_hash'),
            (bool) $u->accept_terms, (bool) $u->accept_agreement, (bool) $u->accept_code_of_conduct,
        ], JSON_THROW_ON_ERROR));
    }

    // Existing applications without a BA retain their original reference.
    if ($baId === '') {
        return $reference;
    }

    // Bind assigned-BA review evidence to the specific BA.
    return VerifiedKyc::fingerprint(
        $registeredDocumentReview ? 'manual-registered-document-review-v1' : 'manual-application-assigned-ba-v1',
        json_encode([
            $reference,
            $userId,
            $baId,
        ], JSON_THROW_ON_ERROR)
    );
}

private function assertIssuedBaOwnership(
    User $user,
    string $baId
): void {
    $state = DB::table('ignite_registration_states')
        ->where('user_id', $user->id)
        ->lockForUpdate()
        ->first();

    $identityHash = hash_hmac(
        'sha256',
        json_encode([
            'user_id' => (int) $user->id,
            'phone' => trim((string) $user->phone),
            'email' => strtolower(trim((string) $user->email)),
            'full_name' => mb_strtoupper(
                trim((string) $user->full_name),
                'UTF-8'
            ),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        (string) config('app.key')
    );

    if (
        !$state
        || $state->attempt_status !== 'issued'
        || empty($state->attempt_ref)
        || (string) $state->issued_ba_id !== $baId
        || !hash_equals(
            (string) $state->attempt_identity_hash,
            $identityHash
        )
    ) {
        self::fail(
            'Existing BA ownership could not be verified.'
        );
    }

    $duplicate = DB::table('users')
        ->where('distributor_id', $baId)
        ->where('id', '!=', $user->id)
        ->exists();

    if ($duplicate) {
        self::fail(
            'Distributor ID is already assigned to another account.'
        );
    }

    if (
        !empty($state->approved_ba_id)
        && (string) $state->approved_ba_id !== $baId
    ) {
        self::fail(
            'Conflicting BA ownership record found.'
        );
    }
}

    /**
     * Verify an exact JSON payload signed with Ed25519 by an independent issuer.
     * Public key is server configuration, never supplied by the applicant.
     * Payload contract: version=1, issuer, audience, user_id (int), application_ref,
     * evidence_id, issued_at and expires_at (Unix seconds), checks (strict booleans).
     * A valid result is evidence for review only; it is not permission to register.
     */
    public function verify(int $userId, Admin $admin, string $payload, string $signatureBase64): array
    {
        self::requireReviewPermission($admin);
        $issuer = config('manual_verification.issuer');
        $audience = config('manual_verification.audience');
        $publicKeyBase64 = config('manual_verification.public_key');
        if (!is_string($issuer) || $issuer === '' || !is_string($audience) || $audience === ''
            || !is_string($publicKeyBase64) || !function_exists('sodium_crypto_sign_verify_detached')) {
            abort(503, 'Independent manual verification is not configured.');
        }
        $key = base64_decode($publicKeyBase64, true);
        $sig = base64_decode($signatureBase64, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            abort(503, 'Manual verification public key is invalid.');
        }
        if (strlen($payload) > 16384 || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($sig, $payload, $key)) {
            self::fail('Independent evidence signature could not be verified.');
        }
        try { $e = json_decode($payload, true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException $ex) { self::fail('Invalid evidence format.'); }
        $now = now()->timestamp;
        if (!is_array($e) || ($e['version'] ?? null) !== 1
            || ($e['issuer'] ?? null) !== $issuer || ($e['audience'] ?? null) !== $audience
            || ($e['user_id'] ?? null) !== $userId
            || !is_string($e['evidence_id'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $e['evidence_id'])
            || !is_int($e['issued_at'] ?? null) || !is_int($e['expires_at'] ?? null)
            || $e['issued_at'] > $now || $e['expires_at'] <= $now
            || $e['expires_at'] <= $e['issued_at'] || $e['expires_at'] - $e['issued_at'] > 86400
            || !is_string($e['application_ref'] ?? null)
            || !is_array($e['checks'] ?? null)) {
            self::fail('Independent evidence is invalid, expired or belongs to another application.');
        }
        foreach (self::CHECKS as $check) {
            if (($e['checks'][$check] ?? null) !== true) self::fail('One or more independent ownership checks remain incomplete.');
        }
        if (!hash_equals($this->applicationReference($userId, $admin), $e['application_ref'])) {
            self::fail('Application changed after review. Independent verification must be repeated.');
        }
        // An unresolved legacy hash is NOT a successful match. The independent issuer
        // must establish the same original BA identity and uniqueness against legacy data.
        $scope = DB::table('registration_manual_kyc_reviews')->useWritePdo()
            ->where('user_id', $userId)->value('check_scope');
        if ($scope === self::LEGACY_RECONCILIATION_SCOPE && (
            ($e['checks']['legacy_ba_identity_match'] ?? null) !== true ||
            ($e['checks']['legacy_identity_uniqueness'] ?? null) !== true
        )) {
            self::fail('Independent legacy BA identity reconciliation and uniqueness evidence is required.');
        }
        return [
            'user_id' => $userId,
            'evidence_id' => $e['evidence_id'],
            'issuer' => $issuer,
            'evidence_signature_valid' => true,
            'application_reference_matches' => true,
            'application_ref' => $e['application_ref'],
            'evidence_expires_at' => $e['expires_at'],
            'can_submit_registration' => false,
        ];
    }
}
