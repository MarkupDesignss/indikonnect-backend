<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read-only queue for submitted manual applications. Never grants KYC approval. */
final class ManualRegistrationQueueController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeReviewer($request);
        $input = $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
        ]);
        $applications = $this->query()
            ->orderByDesc('a.submitted_at')
            ->orderByDesc('a.user_id')
            ->paginate((int) ($input['per_page'] ?? 25));
        $applications->through(fn ($row) => $this->summarize($row));
        return response()->json(['status' => true, 'data' => $applications])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $userId): JsonResponse
    {
        $this->authorizeReviewer($request);
        $row = $this->query()->where('a.user_id', $userId)->first();
        abort_unless($row, 404, 'Pending manual application not found.');
        return response()->json(['status' => true, 'data' => $this->summarize($row)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function authorizeReviewer(Request $request): void
    {
        $admin = $request->user();
        $permission = (string) config('digilocker.approval_permission', 'kyc.approve');
        abort_unless($admin instanceof Admin && $permission !== '' && $admin->hasPermission($permission),
            403, 'KYC review permission required.');
    }

    private function query()
    {
        // Select metadata only. Never return raw identity numbers, images, tokens,
        // encrypted bank payloads or exact coordinates through this endpoint.
        return DB::table('registration_pending_applications as a')->useWritePdo()
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('registration_manual_kyc_reviews as r', 'r.user_id', '=', 'a.user_id')
            ->leftJoin('registration_manual_application_details as d', 'd.user_id', '=', 'a.user_id')
            ->where('u.account_type', 'distributor')
            ->where('u.is_registered', 0)
            ->select([
                'a.user_id', 'a.submitted_at', 'a.acknowledgement_version',
                'u.registration_step', 'u.is_active', 'u.distributor_status',
                'r.state as review_state', 'r.expires_at', 'r.consented_at',
                'r.aadhaar_duplicate_checked_at', 'r.pan_duplicate_checked_at',
                'r.check_method', 'r.check_scope',
                'd.bank_duplicate_checked_at', 'd.location_saved_at',
                'd.submitted_at as details_submitted_at',
            ])
            ->selectRaw("CASE WHEN u.distributor_id IS NOT NULL AND u.distributor_id <> '' THEN 1 ELSE 0 END AS ba_assigned")
            ->selectRaw("CASE WHEN r.masked_aadhaar_photo IS NOT NULL AND r.masked_aadhaar_photo <> '' THEN 1 ELSE 0 END AS aadhaar_document_received")
            ->selectRaw("CASE WHEN r.pan_photo IS NOT NULL AND r.pan_photo <> '' THEN 1 ELSE 0 END AS pan_document_received")
            ->selectRaw("CASE WHEN d.bank_payload IS NOT NULL AND d.bank_payload <> '' THEN 1 ELSE 0 END AS bank_details_received")
            ->selectRaw("CASE WHEN d.location_payload IS NOT NULL AND d.location_payload <> '' THEN 1 ELSE 0 END AS location_received");
    }

    private function summarize(object $row): array
    {
        $expired = !$row->expires_at || \Illuminate\Support\Carbon::parse($row->expires_at)->lte(now());
        $complete = $row->consented_at && $row->aadhaar_document_received && $row->pan_document_received
            && $row->bank_details_received && $row->location_received && $row->details_submitted_at
            && $row->aadhaar_duplicate_checked_at && $row->pan_duplicate_checked_at
            && $row->bank_duplicate_checked_at && $row->location_saved_at
            && $row->check_method === 'manual_entry_db_check';
        $reviewStatus = !$row->is_active || $row->ba_assigned || (int) $row->registration_step !== 2
            ? 'reconciliation_required'
            : ($expired ? 'review_expired' : ($row->review_state !== 'pending_review' || !$complete
                ? 'review_details_required' : 'awaiting_ownership_verification'));
        return [
            'user_id' => (int) $row->user_id,
            'registration_step' => (int) $row->registration_step,
            'submitted_at' => $row->submitted_at,
            'review_expires_at' => $row->expires_at,
            'distributor_status' => $row->distributor_status,
            'review_status' => $reviewStatus,
            'documents_received' => [
                'aadhaar' => (bool) $row->aadhaar_document_received,
                'pan' => (bool) $row->pan_document_received,
                'bank' => (bool) $row->bank_details_received,
                'location' => (bool) $row->location_received,
            ],
            'duplicate_check_recorded_at' => [
                'aadhaar' => $row->aadhaar_duplicate_checked_at,
                'pan' => $row->pan_duplicate_checked_at,
                'bank' => $row->bank_duplicate_checked_at,
            ],
            'check_scope' => $row->check_scope,
            'ownership_verification_confirmed_by_this_endpoint' => false,
            'can_submit_registration' => false,
        ];
    }
}
