<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\DistributorProfile;
use App\Models\Admin;
use App\Models\AdminNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class KycController extends Controller
{
    /**
     * List pending applications.
     * GET /api/admin/kyc/applications
     */
    public function pendingApplications(Request $request)
    {
        $this->requireKycAdmin($request);

        $applications = DistributorProfile::with('user')
            ->whereIn('application_status', ['submitted', 'under_review'])
            ->orderBy('submitted_at', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $applications->map(function ($profile) {
                return [
                    'id' => $profile->id,
                    'user_id' => $profile->user_id,
                    'name' => $profile->user->full_name ?? 'N/A',
                    'email' => $profile->user->email ?? 'N/A',
                    'phone' => $profile->user->phone ?? 'N/A',
                    'application_status' => $profile->application_status,
                    'kyc_status' => $profile->kyc_status,
                    'submitted_at' => $profile->submitted_at?->toDateTimeString(),
                    'aadhaar_verified' => (bool) $profile->aadhaar_verified,
                    'pan_verified' => (bool) $profile->pan_verified,
                    'bank_verified' => (bool) $profile->bank_verified,
                ];
            }),
            'total' => $applications->count(),
        ]);
    }

    /**
     * Approve application.
     * POST /api/admin/kyc/applications/{userId}/approve
     */
    public function approve($userId, Request $request)
    {
        $admin=$request->user();
        if(!$admin instanceof \App\Models\Admin) return response()->json(['success'=>false,'message'=>'Forbidden'],403);
        \App\Services\Identity\VerifiedKyc::approve((int)$userId,$admin);
        return response()->json(['success'=>true,'message'=>'Application approved. Distributor account activated.','user_id'=>(int)$userId,'new_status'=>'approved']);
    }

    /**
     * Reject application.
     * POST /api/admin/kyc/applications/{userId}/reject
     */
    public function reject($userId, Request $request)
    {
        if (!$request->user() instanceof \App\Models\Admin || !$request->user()->hasPermission((string)config('digilocker.approval_permission','kyc.approve'))) return response()->json(['success'=>false,'message'=>'Forbidden'],403);
        $request->validate([
            'reason' => 'required|string|max:500'
        ]);

        $user = User::findOrFail($userId);
        $profile = DistributorProfile::where('user_id', $user->id)->first();

        if (!$profile) {
            return response()->json(['success' => false, 'message' => 'Distributor profile not found.'], 404);
        }

        if (!in_array($profile->application_status, ['submitted', 'under_review'])) {
            return response()->json([
                'success' => false,
                'message' => 'This application cannot be rejected. Current status: ' . $profile->application_status
            ], 422);
        }

        $profile->application_status = 'rejected';
        $profile->kyc_status = 'rejected';
        $profile->reviewed_at = now();
        $profile->reviewed_by = Auth::id();
        $profile->rejection_reason = $request->reason;
        $profile->save();

        // Optionally close the account or keep it pending
        // $user->distributor_status = 'closed';

        $this->createAdminNotification('KYC Rejected', "Application for {$user->full_name} has been rejected. Reason: {$request->reason}", $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Application rejected.',
            'user_id' => $user->id,
            'new_status' => 'rejected',
            'reason' => $request->reason
        ]);
    }

    /**
     * Return application for correction.
     * POST /api/admin/kyc/applications/{userId}/return
     */
    public function returnForCorrection($userId, Request $request)
    {
        if (!$request->user() instanceof \App\Models\Admin || !$request->user()->hasPermission((string)config('digilocker.approval_permission','kyc.approve'))) return response()->json(['success'=>false,'message'=>'Forbidden'],403);
        $request->validate([
            'reason' => 'required|string|max:500'
        ]);

        $user = User::findOrFail($userId);
        $profile = DistributorProfile::where('user_id', $user->id)->first();

        if (!$profile) {
            return response()->json(['success' => false, 'message' => 'Distributor profile not found.'], 404);
        }

        if (!in_array($profile->application_status, ['submitted', 'under_review'])) {
            return response()->json([
                'success' => false,
                'message' => 'This application cannot be returned. Current status: ' . $profile->application_status
            ], 422);
        }

        $profile->application_status = 'returned';
        // kyc_status remains 'pending'
        $profile->reviewed_at = now();
        $profile->reviewed_by = Auth::id();
        $profile->rejection_reason = $request->reason; // This is the correction reason
        $profile->save();

        $this->createAdminNotification('KYC Returned', "Application for {$user->full_name} has been returned for correction. Reason: {$request->reason}", $user->id);

        // Fire notification to user
        // event(new DistributorApplicationReturned($user, $request->reason));

        return response()->json([
            'success' => true,
            'message' => 'Application returned for correction.',
            'user_id' => $user->id,
            'new_status' => 'returned',
            'reason' => $request->reason
        ]);
    }

    /**
     * Get a specific application details (for admin view)
     */
    public function show($userId, Request $request)
    {
        $this->requireKycAdmin($request);
        $user = User::with('distributorProfile')->findOrFail($userId);
        $profile = $user->distributorProfile;

        if (!$profile) {
            return response()->json(['success' => false, 'message' => 'Profile not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'distributor_status' => $user->distributor_status,
                ],
                'profile' => [
                    'id' => $profile->id,
                    'application_status' => $profile->application_status,
                    'kyc_status' => $profile->kyc_status,
                    'submitted_at' => $profile->submitted_at?->toDateTimeString(),
                    'reviewed_at' => $profile->reviewed_at?->toDateTimeString(),
                    'reviewed_by' => $profile->reviewed_by ? Admin::find($profile->reviewed_by)?->name : null,
                    'rejection_reason' => $profile->rejection_reason,
                    'aadhaar_verified' => $profile->aadhaar_verified,
                    'pan_verified' => $profile->pan_verified,
                    'bank_verified' => $profile->bank_verified,
                    // Mask sensitive data
                    'aadhaar_last4' => $profile->aadhaar_last4 ?? null,
                    'pan_last4' => $profile->pan_last4 ?? null,
                    'account_last4' => $profile->account_last4 ?? null,
                ]
            ]
        ]);
    }

    /** Read-only queue for submitted manual applications; no document or contact data. */
    public function manualPendingApplications(Request $request)
    {
        $this->requireKycAdmin($request);
        // Separate read-only support queue: never grants document or portal access.
        if ($request->query('view') === 'reconciliation') {
            $cases = \Illuminate\Support\Facades\DB::table('registration_manual_kyc_reviews as r')
                ->join('users as u', 'u.id', '=', 'r.user_id')
                ->leftJoin('registration_pending_applications as a', 'a.user_id', '=', 'u.id')
                ->leftJoin('distributor_profiles as p', 'p.user_id', '=', 'u.id')
                ->where('u.account_type', 'distributor')
                ->where('u.is_registered', 1)
                ->where('r.state', 'pending_review')
                ->where(function ($q) {
                    $q->whereNull('p.user_id')->orWhere('p.kyc_status', 'pending');
                })
                ->orderBy('u.id')
                ->paginate(50, ['u.id as user_id', 'u.full_name', 'u.registration_step',
                    'a.submitted_at', 'r.expires_at', 'p.kyc_status', 'p.application_status',
                    'p.registration_completed']);
            return response()->json(['success' => true, 'data' => $cases,
                'verification_status' => 'pending', 'review_mode' => 'reconciliation_read_only'])
                ->header('Cache-Control', 'no-store, private');
        }
        $rows = \Illuminate\Support\Facades\DB::table('registration_pending_applications as a')
            ->join('registration_manual_kyc_reviews as r', 'r.user_id', '=', 'a.user_id')
            ->join('registration_manual_application_details as d', 'd.user_id', '=', 'a.user_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('r.state', 'pending_review')->where('u.account_type', 'distributor')
            ->where('u.is_registered', 0)->whereNotNull('a.submitted_at')
            ->orderBy('a.submitted_at')->orderBy('a.user_id')
            ->paginate(50, ['a.user_id', 'u.full_name', 'a.submitted_at', 'r.expires_at', 'u.registration_step']);
        return response()->json(['success' => true, 'data' => $rows, 'verification_status' => 'pending'])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Obtain an application reference for an independently controlled verifier. */
    public function manualApplicationReference($userId, Request $request, \App\Services\Identity\ManualVerification $service)
    {
        $admin = $this->requireKycAdmin($request);
        $documentScope = $request->query('purpose') === 'document_review';
        $reference = $documentScope
            ? $service->documentApplicationReference((int) $userId, $admin)
            : $service->applicationReference((int) $userId, $admin);
        return response()->json(['success' => true, 'application_ref' => $reference, 'can_submit_registration' => false])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Check a trusted issuer signature; does not enroll or approve any identity. */
    public function verifyManualEvidence($userId, Request $request, \App\Services\Identity\ManualVerification $service)
    {
        $admin = $this->requireKycAdmin($request);
        $input = $request->validate(['payload' => 'required|string|max:16384', 'signature' => 'required|string|max:128']);
        return response()->json(['success' => true, 'data' => $service->verify((int) $userId, $admin, $input['payload'], $input['signature'])])
            ->header('Cache-Control', 'no-store, private');
    }

    public function manualDocumentImage($userId, $document, Request $request, \App\Services\Identity\ManualDocumentReview $service)
    {
        $admin=$this->requireKycAdmin($request);
        $ref=$request->validate(['application_ref'=>'required|string|regex:/^[a-f0-9]{64}$/D'])['application_ref'];
        return response($service->image((int)$userId,$admin,$ref,$document,true),200,['Content-Type'=>'image/jpeg','Cache-Control'=>'no-store, private','X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'attachment; filename="kyc-document.jpg"']);
    }

    public function manualDocumentStatus($userId, Request $request, \App\Services\Identity\ManualDocumentReview $service)
    {
        $admin=$this->requireKycAdmin($request);
        $ref=$request->validate(['application_ref'=>'required|string|regex:/^[a-f0-9]{64}$/D'])['application_ref'];
        return response()->json(['success'=>true,'data'=>$service->status((int)$userId,$admin,$ref,true)])->header('Cache-Control','no-store, private');
    }

    public function manualDocumentDecision(
        $userId, $document, Request $request,
        \App\Services\Identity\ManualDocumentReview $service
    ) {
        $admin = $this->requireKycAdmin($request);
        $userId = (int) $userId;
        abort_unless(in_array($document, ['aadhaar', 'pan', 'bank'], true), 422, 'Invalid document type.');
        $data = $request->validate([
            'application_ref' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'decision' => 'required|in:accepted,rejected',
            'reason_code' => 'nullable|required_if:decision,rejected|in:missing,unreadable,details_mismatch,invalid_document,ownership_unclear,other',
            'verification_reference' => ['nullable', 'required_with:verification_method', 'string', 'regex:/^case_[A-Za-z0-9_-]{16,64}$/D'],
            'verification_method' => 'nullable|required_with:verification_reference|in:issuer_record,original_document_check,bank_confirmation',
        ]);

        $result = $service->decide($userId, $admin, $data['application_ref'], $document,
            $data['decision'], $data['reason_code'] ?? null, true);
        $allAccepted = $result['all_documents_accepted'];
        $documentReview = $result['document_review_status'];

        // The review service must confirm persisted, verified membership.
        // Document acceptance alone is not an access grant.
        $approved = $allAccepted === true
            && ($result['final_approval_completed'] ?? false) === true
            && ($result['identity_verification_status'] ?? null) === 'verified'
            && ($result['registration_completed'] ?? false) === true
            && ($result['registration_blocker'] ?? null) === null;

        $result['can_login'] = $approved;
        $result['can_access_distributor_portal'] = $approved;
        \Illuminate\Support\Facades\Log::info('[MANUAL_KYC][DOCUMENT_DECISION]', [
            'user_id' => $userId, 'admin_id' => $admin->id, 'document' => $document,
            'decision' => $data['decision'],
            'previous_registration_step' => $result['previous_registration_step'],
            'previous_review_step' => $result['previous_review_step'],
            'registration_step' => $result['registration_step'],
            'manual_review_step' => $result['manual_review_step'],
            'document_review_status' => $documentReview,
        ]);
        $documents = [];
        foreach (['aadhaar', 'pan', 'bank'] as $doc) {
            $documents[$doc] = ['status' => $result['documents'][$doc]['status'],
                'accepted' => $result[$doc.'_accepted']];
        }
        return response()->json([
            'success' => true, 'status' => true,
            'code' => $approved ? 'MANUAL_KYC_MEMBERSHIP_APPROVED' : match ($documentReview) {
                'accepted' => 'MANUAL_KYC_DOCUMENTS_ACCEPTED',
                'rejected' => 'KYC_DOCUMENT_REJECTED',
                default => 'KYC_DOCUMENT_REVIEW_PENDING',
            },
            'message' => $approved ? 'Membership approved. You may now sign in.' : match ($documentReview) {
                'accepted' => $result['finalization_message'] ?? 'All documents accepted. Verified identity enrollment and registration approval must complete before login.',
                'rejected' => 'Document rejection saved successfully.',
                default => 'Document decision saved successfully.',
            },
            'data' => $result, 'user_id' => $userId, 'decision_saved' => true,
            'registration_step' => $result['registration_step'],
            'manual_review_step' => $result['manual_review_step'],
            'documents' => $documents,
            'aadhaar_accepted' => $result['aadhaar_accepted'],
            'pan_accepted' => $result['pan_accepted'],
            'bank_accepted' => $result['bank_accepted'],
            'document_review_status' => $documentReview,
            'all_documents_accepted' => $allAccepted,
            'document_review_completed' => $allAccepted,
            'can_view_application_review' => $allAccepted,
            'pending_application_submitted' => true, 'application_completed' => true,
            'application_submitted' => true, 'can_login' => $approved,
            'can_access_distributor_portal' => $approved,
            'registration_completed' => $result['registration_completed'],
            'verification_status' => $approved ? 'verified' : 'pending', 'can_submit_registration' => false,
            'manual_verifier_configured' => $result['manual_verification_configured'],
            'registration_blocker' => $result['registration_blocker'],
            'verification_metadata_saved' => false,
            'is_complete' => $approved,
            'final_approval_completed' => $approved,
            'finalization_status' => $result['finalization_status'] ?? null,
            'next_action' => $approved ? 'login' : match ($documentReview) {
                'accepted' => 'await_ownership_review',
                'rejected' => 'resolve_document_rejection',
                default => 'await_document_review',
            },
        ], 200)->header('Cache-Control', 'no-store, private');
    }

    private function requireKycAdmin(Request $request): Admin
    {
        $admin = $request->user();
        abort_unless($admin instanceof Admin && $admin->hasPermission((string) config('digilocker.approval_permission', 'kyc.approve')), 403);
        return $admin;
    }

    // ========== Helper ==========

    private function createAdminNotification($title, $message, $userId)
    {
        AdminNotification::create([
            'admin_id' => Auth::id(),
            'type' => 'kyc_review',
            'title' => $title,
            'message' => $message,
            'reference_type' => 'user',
            'reference_id' => $userId,
            'priority' => 'high',
            'extra_data' => json_encode([
                'user_id' => $userId,
                'action_by' => Auth::id(),
                'action_at' => now()->toDateTimeString(),
            ]),
        ]);
    }
}
