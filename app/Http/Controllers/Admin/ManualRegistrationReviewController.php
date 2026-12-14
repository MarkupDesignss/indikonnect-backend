<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Identity\ManualVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Review workbench: never creates identity claims, an Ignite member, or login tokens. */
final class ManualRegistrationReviewController extends Controller
{
    private function reviewer(Request $request): Admin
    {
        $admin = $request->user();
        $permission = (string) config('digilocker.approval_permission', 'kyc.approve');
        abort_unless($admin instanceof Admin && $permission !== '' && $admin->hasPermission($permission), 403);
        return $admin;
    }

    private function issuerReady(): bool
    {
        $issuer = config('manual_verification.issuer');
        $audience = config('manual_verification.audience');
        $key = config('manual_verification.public_key');
        return is_string($issuer) && trim($issuer) !== '' && strlen($issuer) <= 128
            && is_string($audience) && trim($audience) !== '' && is_string($key)
            && function_exists('sodium_crypto_sign_verify_detached')
            && strlen((string) base64_decode($key, true)) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
    }

    private function result(array $data): JsonResponse
    {
        return response()->json(['status' => true] + $data)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $this->reviewer($request);
        $input = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100', 'page' => 'sometimes|integer|min:1']);
        // LEFT JOIN deliberately includes missing users instead of hiding orphan receipts.
        $rows = DB::table('registration_pending_applications as a')->useWritePdo()
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->select(['a.user_id', 'a.submitted_at', 'u.id as existing_user_id', 'u.registration_step', 'u.is_registered', 'u.is_active', 'u.account_type', 'u.distributor_status'])
            ->selectRaw("CASE WHEN u.distributor_id IS NOT NULL AND u.distributor_id <> '' THEN 1 ELSE 0 END AS ba_assigned")
            ->orderByDesc('a.submitted_at')->orderByDesc('a.user_id')->paginate((int) ($input['per_page'] ?? 25));
        $rows->through(static function ($row): array {
            $state = $row->existing_user_id === null ? 'orphan_receipt' : (
                (int) $row->is_registered === 1 ? 'already_registered_review_separately' : (
                    (int) $row->is_active !== 1 || $row->account_type !== 'distributor' || (int) $row->registration_step !== 2 || (int) $row->ba_assigned === 1
                    ? 'reconciliation_required' : 'awaiting_manual_review'));
            return ['user_id' => (int) $row->user_id, 'submitted_at' => $row->submitted_at,
                'registration_step' => $row->registration_step === null ? null : (int) $row->registration_step,
                'state' => $state, 'ba_assigned' => (bool) $row->ba_assigned];
        });
        return $this->result(['issuer_configured_and_key_format_valid' => $this->issuerReady(), 'applications' => $rows]);
    }

    // Read-only preflight. The existing approval endpoint independently rechecks
    // permission and verified identity inside its own transaction.
    private function finalApprovalReadiness(int $userId): array
    {
        $blocked = static fn (string $reason): array => ['state' => 'blocked', 'reason' => $reason];
        try {
            $user = \App\Models\User::query()->useWritePdo()->find($userId);
            if (!$user || !$user->is_registered || !$user->is_active ||
                in_array($user->distributor_status, ['suspended','withdrawn','closed','rejected','blocked'], true)) {
                return $blocked('account_unavailable');
            }
            if (!\App\Services\Identity\VerifiedKyc::manualEvidence($user)) {
                return $blocked('verified_evidence_missing');
            }
            $profile = \App\Services\Identity\VerifiedKyc::profile($user);
            \App\Services\Identity\VerifiedKyc::assertApproval($user, $profile);
            \App\Services\Identity\VerifiedKyc::assertComplete($user, $profile, true);
            if ($profile->application_status === 'approved' && $profile->kyc_status === 'verified' && $user->distributor_status === 'active') {
                \App\Services\Identity\VerifiedKyc::assertApproved($user, $profile);
                return ['state' => 'approved', 'reason' => 'membership_approved'];
            }
            return ['state' => 'eligible', 'reason' => 'verified_and_ready'];
        } catch (ValidationException $e) {
            return $blocked('registration_or_identity_incomplete');
        } catch (\Throwable $e) {
            // Do not return identity data, SQL or exception details to the browser.
            return $blocked('verification_service_unavailable');
        }
    }

    public function show(Request $request, int $userId, ManualVerification $service): JsonResponse
    {
        $admin = $this->reviewer($request);
        $receipt = DB::table('registration_pending_applications')->useWritePdo()->where('user_id', $userId)->first(['user_id','submitted_at']);
        abort_unless($receipt, 404, 'Application receipt not found.');
        $user = DB::table('users')->useWritePdo()->where('id', $userId)->first(['id','registration_step','is_registered','is_active','account_type','distributor_status','phone_verified_at','email_verified_at','distributor_id']);
        $base = ['user_id' => $userId, 'submitted_at' => $receipt->submitted_at, 'can_submit_registration' => false,
            'issuer_configured_and_key_format_valid' => $this->issuerReady()];
        if (!$user) return $this->result($base + ['state' => 'orphan_receipt',
            'application_eligible_for_signed_review' => false, 'blockers' => ['account_unavailable'],
            'final_approval' => ['state' => 'blocked', 'reason' => 'account_unavailable']]);
        $r = DB::table('registration_manual_kyc_reviews')->useWritePdo()->where('user_id', $userId)->first(['state','expires_at','consented_at','aadhaar_duplicate_checked_at','pan_duplicate_checked_at']);
        $d = DB::table('registration_manual_application_details')->useWritePdo()->where('user_id', $userId)->first(['bank_duplicate_checked_at','location_saved_at','submitted_at']);
        $p = DB::table('distributor_profiles')->useWritePdo()->where('user_id', $userId)->limit(2)->get(['aadhaar_verified','pan_verified','bank_verified','registration_completed','application_status','kyc_status']);
        $profile = $p->count() === 1 ? $p->first() : null;
        $reference = null;
        $blockers = [];
        try { $reference = $service->applicationReference($userId, $admin); }
        catch (ValidationException $e) { $blockers[] = 'application_not_eligible_for_signed_review'; }
        $documentReference = null;
        try { $documentReference = $service->documentApplicationReference($userId, $admin); }
        catch (ValidationException $e) { $blockers[] = 'document_review_requires_reconciliation'; }
        if (!$profile) $blockers[] = 'distributor_profile_missing_or_ambiguous';
        elseif (!$profile->registration_completed) $blockers[] = 'profile_registration_incomplete';
        if ($profile && $profile->application_status === 'draft') $blockers[] = 'application_still_draft';
        if (empty($user->distributor_id)) $blockers[] = 'ba_id_missing';
        if ($user->is_registered && $reference === null) $blockers[] = 'registered_account_signed_enrollment_requires_reconciliation';
        if (!$base['issuer_configured_and_key_format_valid']) $blockers[] = 'trusted_issuer_not_configured';
        $records = DB::table('registration_manual_verified_attestations')->useWritePdo()->where('user_id', $userId)
            ->orderByDesc('id')->limit(25)->get(['id','application_ref','evidence_expires_at']);
        $recordMetadata = $records->map(static function ($record) use ($reference): array {
            return ['record_id' => (int) $record->id, 'expires_at' => $record->evidence_expires_at,
                'matches_current_application_reference' => $reference !== null && hash_equals($reference, (string) $record->application_ref),
                'signature_revalidated_here' => false];
        });
        if ($records->isEmpty()) $blockers[] = 'no_independent_evidence_recorded';
        // Existing attestation format is review-only and does not establish a canonical cross-provider subject.
        $blockers[] = 'verified_identity_enrollment_handoff_not_implemented';
        return $this->result($base + [
            'state' => 'manual_review_required', 'registration_step' => (int) $user->registration_step,
            'application_reference' => $reference, 'application_eligible_for_signed_review' => $reference !== null,
            'document_review_available' => $documentReference !== null,
            'phone_email_verified' => (bool) ($user->phone_verified_at && $user->email_verified_at),
            'application_progress' => ['aadhaar_duplicate_check_recorded' => (bool) $r?->aadhaar_duplicate_checked_at,
                'pan_duplicate_check_recorded' => (bool) $r?->pan_duplicate_checked_at,
                'bank_duplicate_check_recorded' => (bool) $d?->bank_duplicate_checked_at,
                'location_saved' => (bool) $d?->location_saved_at, 'details_submitted' => (bool) $d?->submitted_at],
            'stored_profile_flags_not_revalidated' => ['aadhaar' => (bool) $profile?->aadhaar_verified,
                'pan' => (bool) $profile?->pan_verified, 'bank' => (bool) $profile?->bank_verified],
            'recorded_attestations' => $recordMetadata, 'blockers' => $blockers,
            'final_approval' => $this->finalApprovalReadiness($userId),
            'is_registered' => (bool) $user->is_registered,
            'registration_completed' => (bool) $profile?->registration_completed,
            'application_status' => $profile?->application_status,
            'kyc_status' => $profile?->kyc_status,
            'ba_assigned' => !empty($user->distributor_id),
            'required_independent_checks' => ['aadhaar_authenticity','aadhaar_ownership','pan_validity','pan_ownership','name_dob_match','bank_ownership','location_eligibility'],
        ]);
    }
}
