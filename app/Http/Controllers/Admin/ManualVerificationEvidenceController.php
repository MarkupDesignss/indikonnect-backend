<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Identity\ManualVerification;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManualVerificationEvidenceController extends Controller
{
    private function reviewer(Request $request): Admin
    {
        $admin = $request->user();
        abort_unless($admin instanceof Admin && $admin->hasPermission(
            (string) config('digilocker.approval_permission', 'kyc.approve')
        ), 403);
        return $admin;
    }

    public function reference(Request $request, int $userId, ManualVerification $service): JsonResponse
    {
        $admin = $this->reviewer($request);
        return response()->json([
            'status' => true,
            'user_id' => $userId,
            'application_ref' => $service->applicationReference($userId, $admin),
            'can_submit_registration' => false,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, int $userId, ManualVerification $service): JsonResponse
    {
        $admin = $this->reviewer($request);
        $input = $request->validate([
            'payload' => 'required|string|max:16384',
            'signature' => 'required|string|max:128',
        ]);
        // Outer transaction keeps the application locks acquired by the verifier
        // held until the attestation is recorded. This does not assign identity claims.
        try {
            $result = DB::transaction(function () use ($service, $userId, $admin, $input): array {
                $verified = $service->verify($userId, $admin, $input['payload'], $input['signature']);
                $e = json_decode($input['payload'], true, 16, JSON_THROW_ON_ERROR);
                $fields = ['version','issuer','audience','user_id','application_ref','evidence_id','issued_at','expires_at','checks'];
                $checks = ['aadhaar_authenticity','aadhaar_ownership','pan_validity','pan_ownership','name_dob_match','bank_ownership','location_eligibility'];
                if (array_diff(array_keys($e), $fields) || array_diff(array_keys($e['checks']), $checks)
                    || strlen($verified['issuer']) > 128) {
                    throw ValidationException::withMessages(['payload' => ['Unexpected evidence fields or issuer length.']]);
                }
                $digest = hash('sha256', $input['payload']);
                $key = base64_decode((string) config('manual_verification.public_key'), true);
                // verify() has already checked the key, signature, owner, draft and expiry.
                $existing = DB::table('registration_manual_verified_attestations')
                    ->where('issuer', $verified['issuer'])->where('evidence_id', $verified['evidence_id'])
                    ->lockForUpdate()->first();
                if ($existing) {
                    abort_unless((int) $existing->user_id === $userId
                        && hash_equals($existing->application_ref, $e['application_ref'])
                        && hash_equals($existing->payload_digest, $digest)
                        && hash_equals($existing->signing_key_digest, hash('sha256', $key)), 409, 'Evidence identifier already recorded.');
                    return ['record_id' => $existing->id, 'already_recorded' => true];
                }
                $id = DB::table('registration_manual_verified_attestations')->insertGetId([
                    'user_id' => $userId,
                    'recorded_by' => $admin->id,
                    'issuer' => $verified['issuer'],
                    'evidence_id' => $verified['evidence_id'],
                    'application_ref' => $e['application_ref'],
                    'payload_digest' => $digest,
                    'signing_key_digest' => hash('sha256', $key),
                    'encrypted_payload' => Crypt::encryptString($input['payload']),
                    'signature' => $input['signature'],
                    'evidence_expires_at' => \Illuminate\Support\Carbon::createFromTimestamp($verified['evidence_expires_at'], config('app.timezone', 'UTC')),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                return ['record_id' => $id, 'already_recorded' => false];
            }, 3);
        } catch (QueryException $exception) {
            // Do not expose SQL bindings or sensitive details in the response.
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                abort(409, 'Evidence was concurrently recorded. Reload the application.');
            }
            throw $exception;
        }
        return response()->json([
            'status' => true,
            'message' => 'Independent signed evidence recorded for further review. Registration remains pending.',
            'user_id' => $userId,
            ...$result,
            'can_submit_registration' => false,
        ], $result['already_recorded'] ? 200 : 201)->header('Cache-Control', 'no-store, private');
    }

    /** Revalidate an already recorded attestation against the current submitted draft.
     * This is a preflight only, not an identity claim or registration approval.
     */
    public function recheck(Request $request, int $userId, int $recordId, ManualVerification $service): JsonResponse
    {
        $admin = $this->reviewer($request);
        $result = DB::transaction(function () use ($userId, $recordId, $admin, $service): array {
            // Lock the application before the attestation, matching the intake lock order.
            $reference = $service->applicationReference($userId, $admin);
            $record = DB::table('registration_manual_verified_attestations')
                ->where('user_id', $userId)->where('id', $recordId)->lockForUpdate()->first();
            abort_unless($record, 404, 'Recorded evidence not found.');
            $invalid = static function (): never {
                throw ValidationException::withMessages(['evidence' => ['Recorded evidence is stale or inconsistent. Repeat independent verification.']]);
            };
            if (!hash_equals((string) $record->application_ref, $reference) ||
                !$record->evidence_expires_at ||
                \Illuminate\Support\Carbon::parse($record->evidence_expires_at)->lte(now())) {
                $invalid();
            }
            try {
                $payload = Crypt::decryptString($record->encrypted_payload);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $exception) {
                $invalid();
            }
            $key = base64_decode((string) config('manual_verification.public_key'), true);
            abort_unless(is_string($key) && function_exists('sodium_crypto_sign_verify_detached') &&
                strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 503, 'Independent manual verification is not configured.');
            if (!hash_equals((string) $record->payload_digest, hash('sha256', $payload)) ||
                !hash_equals((string) $record->signing_key_digest, hash('sha256', $key))) {
                $invalid();
            }
            $verified = $service->verify($userId, $admin, $payload, (string) $record->signature);
            if ($verified['issuer'] !== $record->issuer ||
                $verified['evidence_id'] !== $record->evidence_id ||
                $verified['evidence_expires_at'] !== \Illuminate\Support\Carbon::parse($record->evidence_expires_at)->timestamp) {
                $invalid();
            }
            return ['record_id' => $recordId, 'user_id' => $userId,
                'signature_and_application_binding_valid' => true,
                'evidence_expires_at' => $verified['evidence_expires_at']];
        }, 3);
        return response()->json([
            'status' => true,
            ...$result,
            'verification_status' => 'attestation_revalidated',
            'registration_completed' => false,
            'can_submit_registration' => false,
            'message' => 'Recorded independent evidence is valid for review. Verified identity enrollment is still required.',
        ])->header('Cache-Control', 'no-store, private');
    }
}
