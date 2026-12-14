<?php
namespace App\Services\Identity;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/** Human document review only: never creates verified identity claims or grants portal access. */
final class ManualDocumentReview
{
    public function __construct(private ManualVerification $verification) {}

    private function reference(int $id, Admin $admin, string $expected, bool $adminDocumentScope = false): string
    {
        $actual = $adminDocumentScope
            ? $this->verification->documentApplicationReference($id, $admin)
            : $this->verification->applicationReference($id, $admin);
        abort_unless(hash_equals($actual, $expected), 409, 'Application changed. Reload review.');
        return $actual;
    }

    private function documentBytes(int $id, string $document): string
    {
        $row = DB::table('registration_manual_kyc_reviews')->where('user_id',$id)->first();
        $details = DB::table('registration_manual_application_details')->where('user_id',$id)->first();
        abort_unless($row && $details, 404);
        $encrypted = match ($document) {
            'aadhaar' => $row->masked_aadhaar_photo,
            'pan' => $row->pan_photo,
            'bank' => json_decode(Crypt::decryptString($details->bank_payload),true,16,JSON_THROW_ON_ERROR)['bank_proof'] ?? null,
            default => null,
        };
        abort_unless(is_string($encrypted) && $encrypted !== '', 404, 'Document not submitted.');
        $bytes = base64_decode(Crypt::decryptString($encrypted),true);
        abort_unless(is_string($bytes) && strlen($bytes) <= 1048576 && str_starts_with($bytes,"\xFF\xD8"),422,'Invalid stored document.');
        return $bytes;
    }

    public function image(int $id, Admin $admin, string $ref, string $document, bool $adminDocumentScope = false): string
    {
        return DB::transaction(function () use ($id,$admin,$ref,$document,$adminDocumentScope) {
            $this->reference($id,$admin,$ref,$adminDocumentScope);
            return $this->documentBytes($id,$document);
        });
    }

    public function status(int $id, Admin $admin, string $ref, bool $adminDocumentScope = false): array
    {
        return DB::transaction(function () use ($id,$admin,$ref,$adminDocumentScope) {
            $this->reference($id,$admin,$ref,$adminDocumentScope);
            return $this->summary($id,$ref);
        });
    }

    public function decide(int $id, Admin $admin, string $ref, string $document, string $decision, ?string $reason, bool $adminDocumentScope = false): array
    {
        abort_unless(in_array($document,['aadhaar','pan','bank'],true) && in_array($decision,['accepted','rejected'],true),422);
        if ($decision === 'rejected' && !$reason) throw ValidationException::withMessages(['reason_code'=>['A rejection reason is required.']]);
$result = DB::transaction(function () use (
    $id,$admin,$ref,$document,$decision,$reason,$adminDocumentScope
) {
            $ref = $this->reference($id,$admin,$ref,$adminDocumentScope);
            $user = User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $previousStep = (int) $user->registration_step;
            $previousReviewStep = (int) $user->manual_review_step;
            // Missing evidence cannot be accepted. A missing document may be rejected.
            if ($decision === 'accepted') $this->documentBytes($id,$document);
            $q = DB::table('registration_manual_document_decisions')->where('user_id',$id)->where('application_ref',$ref)->where('document',$document);
            $previous = $q->lockForUpdate()->first();
            if ($previous) {
                abort_unless($previous->decision === $decision && $previous->reason_code === $reason,409,'Decision already recorded. Contact a supervisor for correction.');
            } else {
                DB::table('registration_manual_document_decisions')->insert([
                    'user_id'=>$id,'application_ref'=>$ref,'document'=>$document,'decision'=>$decision,
                    'reason_code'=>$reason,'reviewed_by'=>$admin->getKey(),'reviewed_at'=>now(),
                ]);
            }
            $summary = $this->summary($id,$ref);
            $aadhaar = $summary['documents']['aadhaar']['status'] === 'accepted';
            $pan = $summary['documents']['pan']['status'] === 'accepted';
            $bank = $summary['documents']['bank']['status'] === 'accepted';
            $allAccepted = $aadhaar && $pan && $bank;
            $reviewStep = match (true) {
                $allAccepted => 5,
                $aadhaar && $pan => 4,
                $aadhaar => 3,
                default => 2,
            };
            // Atomic progress update. This is not verified identity enrollment.
            $user->forceFill([
                // Reference validation proves a complete submitted receipt, including location.
                // Reconcile older submitted drafts without lowering their progress.
                'registration_step' => max(7, $previousStep),
                'manual_review_step' => $reviewStep,
                'manual_review_application_ref' => $ref,
            ])->saveOrFail();
            return array_merge($summary, [
                'user_id' => $id,
                'previous_registration_step' => $previousStep,
                'previous_review_step' => $previousReviewStep,
                'registration_step' => (int) $user->registration_step,
                'manual_review_step' => (int) $user->manual_review_step,
                'aadhaar_accepted' => $aadhaar,
                'pan_accepted' => $pan,
                'bank_accepted' => $bank,
                'all_documents_accepted' => $allAccepted,
                'document_review_completed' => $allAccepted,
                'registration_completed' => (bool) VerifiedKyc::profile($user)->registration_completed,
              ]);
    });

    if ($result['all_documents_accepted'] === true) {
        $result = array_merge(
            $result,
            $this->finalizeAcceptedReview($id, $admin, $ref)
        );
    }

    return $result;
}

    /** Attempt the existing authorized approval only after valid enrollment. */
    private function finalizeAcceptedReview(int $id, Admin $admin, string $ref): array
    {
        try {
            return DB::transaction(function () use ($id, $admin, $ref) {
                abort_unless($admin->hasPermission((string) config('digilocker.approval_permission', 'kyc.approve')), 403);
                $user = User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $evidence = VerifiedKyc::manualEvidence($user);
                if (!$evidence) {
                    return [
                        'final_approval_completed' => false,
                        'finalization_status' => 'evidence_missing',
                        'finalization_message' => 'Document decisions saved. Verified enrollment is pending.',
                    ];
                }
                if (!hash_equals((string) $user->manual_review_application_ref, $ref) ||
                    !hash_equals((string) $evidence->application_ref, $ref)) {
                    return [
                        'final_approval_completed' => false,
                        'finalization_status' => 'reference_mismatch',
                        'finalization_message' => 'Verification record requires reconciliation.',
                    ];
                }
                $summary = $this->summary($id, $ref);
                if ($summary['document_review_status'] !== 'accepted') {
                    return [
                        'final_approval_completed' => false,
                        'finalization_status' => 'document_review_pending',
                    ];
                }
                VerifiedKyc::approve($id, $admin);
                $user->refresh();
                $profile = VerifiedKyc::profile($user);
                VerifiedKyc::assertApproved($user, $profile);
                return [
                    'final_approval_completed' => true,
                    'finalization_status' => 'approved',
                    'finalization_message' => 'Membership approval completed.',
                    'registration_completed' => (bool) $profile->registration_completed,
                    'identity_verification_status' => 'verified',
                    'registration_blocker' => null,
                ];
            });
        } catch (ValidationException $e) {
            return [
                'final_approval_completed' => false,
                'finalization_status' => 'approval_blocked',
                'finalization_message' => 'Document decisions saved. Membership approval requires review.',
            ];
        } catch (\Throwable $e) {
            report($e);
            return [
                'final_approval_completed' => false,
                'finalization_status' => 'approval_failed',
                'finalization_message' => 'Document decisions saved. Membership approval could not be completed.',
            ];
        }
    }

    private function summary(int $id, string $ref): array
    {
        $rows = DB::table('registration_manual_document_decisions')->where('user_id',$id)->where('application_ref',$ref)->get(['document','decision','reason_code','reviewed_at'])->keyBy('document');
        $docs = [];
        foreach (['aadhaar','pan','bank'] as $doc) {
            $row=$rows->get($doc);
            $docs[$doc]=['status'=>$row?->decision ?? 'pending','reason_code'=>$row?->reason_code,'reviewed_at'=>$row?->reviewed_at];
        }
        $states=array_column($docs,'status');
        return ['documents'=>$docs,'document_review_status'=>in_array('rejected',$states,true)?'rejected':(count(array_filter($states,fn($s)=>$s==='accepted'))===3?'accepted':'pending'),
            'identity_verification_status'=>'not_established_by_document_review',
            'manual_verification_configured'=>ManualVerification::configurationReady(),
            'registration_blocker'=>in_array('rejected',$states,true) ? 'document_rejected' :
                (count(array_filter($states,fn($s)=>$s==='accepted'))!==3 ? 'document_review_pending' :
                (ManualVerification::configurationReady() ? 'independent_evidence_and_enrollment_required' : 'manual_verifier_not_configured')),
            'can_submit_registration'=>false,'can_login'=>false];
    }
}
