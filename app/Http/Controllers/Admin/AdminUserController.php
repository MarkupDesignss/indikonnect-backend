<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\DistributorWelcomeMail;
use App\Models\User;
use App\Models\DistributorProfile;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\UserNotificationSetting;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Sdks\Partner\ResultCode;
use App\Services\NotificationService;
use App\Services\KycVerificationService;
use App\Sdks\Partner\IgniteClient;
use App\Services\AirtelSmsService;
use Illuminate\Support\Facades\Mail;

class AdminUserController extends Controller
{
    protected $airtelSmsService;
    protected NotificationService $notificationService;
    protected KycVerificationService $kyc;
    protected IgniteClient $ignite;

    public function __construct(
        AirtelSmsService $airtelSmsService,
        NotificationService $notificationService,
        KycVerificationService $kyc,
        IgniteClient $ignite
    ) {
        $this->airtelSmsService = $airtelSmsService;
        $this->notificationService = $notificationService;
        $this->kyc = $kyc;
        $this->ignite = $ignite;
    }

    public function verifyPlacementDistributor(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|min:10|max:15',
            'sponsor_id' => 'required|string|max:50',
            'preferred_placement_ba_id' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $sponsorId = $this->placementMainBaId(
                $request->sponsor_id
            );

            $preferredId = $this->placementMainBaId(
                $request->preferred_placement_ba_id ?: $sponsorId
            );

            $data = $this->getRegistrationPlacementOptions(
                $sponsorId,
                $preferredId
            );

            foreach ($data['tracking_centres'] as &$centre) {
                foreach ($centre['placement_sides'] as &$side) {
                    unset($side['placement_member_id']);
                }
                unset($side);
            }
            unset($centre);

            return response()->json([
                'status' => true,
                'message' => 'Distributor verified successfully.',
                'data' => $data,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('[Verify Placement] ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Unable to verify placement right now.',
            ], 503);
        }
    }
    public function store(Request $request)
    {
        // This endpoint must remain behind authenticated admin authorization.
        $request->merge([
            'email' => strtolower(trim((string) $request->email)),
            'phone' => trim((string) $request->phone),
            'distributor_id' => $request->input('distributor_id') ?: $request->input('ba_id'),
        ]);
        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:255',
            'email' => 'required|email|max:191',
            'phone' => 'required|regex:/^[0-9]{10,15}$/',
            'country' => 'nullable|string|max:255',
            'password' => 'required|string|min:8|confirmed',
            'date_of_birth' => 'required|date_format:Y-m-d|before_or_equal:-18 years',
            'terms_condition' => 'required|in:1',
            'sponsor_id' => 'required|string|max:50',
            'distributor_id' => 'nullable|string|max:50',
            'preferred_placement_ba_id' => 'required_without:distributor_id|nullable|string|max:50',
            'placement_tracking_centre' => 'required_without:distributor_id|nullable|in:001,002,003',
            'placement_leg' => 'required_without:distributor_id|nullable|in:left,right',
            'encrypted_aadhaar' => 'required|digits:12',
            'aadhaar_consent' => 'required|in:1',
            'encrypted_pan' => ['required', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'gst_in' => 'nullable|string|max:15',
            'company_name' => 'nullable|string|max:255',
            'bank_holder_name' => 'required|string|max:255',
            'bank_name' => 'required|string|max:255',
            'title' => 'required|string|max:255',
            'type_of_entity' => 'required|string|max:255',
            'branch_name' => 'required|string|max:255',
            'encrypted_bank_account' => 'required|string|max:50',
            'confirm_account_number' => 'required|string|same:encrypted_bank_account',
            'bank_ifsc' => 'required|string|max:20',
            'account_type' => 'required|in:current,savings',
            'location_consent' => 'required|in:0,1',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'accept_terms' => 'required|in:1',
            'accept_agreement' => 'required|in:1',
            'accept_code_of_conduct' => 'required|in:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        }
        $d = $validator->validated();
        $lock = \Illuminate\Support\Facades\Cache::lock('admin-distributor:' . hash('sha256', $d['phone']), 600);
        if (!$lock->get()) {
            return response()->json(['status' => false, 'message' => 'Registration already in progress.'], 409);
        }
        try {
            $matches = User::where('phone', $d['phone'])->orWhere('email', $d['email'])->get();
            if ($matches->count() > 1 || $matches->contains(fn($u) => $u->is_registered || $u->phone !== $d['phone'] || ($u->email && strtolower($u->email) !== $d['email']))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['phone' => 'Phone or email already belongs to an existing account.']);
            }
            $existing = $matches->first();
            $sponsorId = $this->placementMainBaId($d['sponsor_id']);
            $sponsorBase = substr($sponsorId, 0, -4);
            $response = $this->ignite->validateSponsor($sponsorBase);
            if (in_array((string) ($response['code'] ?? ''), ['3001', '2001'], true)) {
                $response = $this->ignite->validateSponsor($sponsorId);
            }
            if ((string) ($response['code'] ?? '') !== (string) ResultCode::OK->value) {
                $this->placementProblem('sponsor_id', 'Invalid sponsor or sponsor validation unavailable.', in_array((string) ($response['code'] ?? ''), ['3001', '2001'], true) ? 422 : 503);
            }
            $baId = $existing?->distributor_id ?: null;
            $preferredId = $existing?->preferred_placement_ba_id;
            $trackingCentre = $existing?->placement_tracking_centre;
            $leg = $existing?->placement_leg;
            $selectedSide = null;
            if (!empty($d['distributor_id'])) {
                $requestedBa = $this->placementMainBaId($d['distributor_id']);
                if ($baId && $this->placementMainBaId($baId) !== $requestedBa) {
                    $this->placementProblem('distributor_id', 'BA ID does not match the saved registration.');
                }
                // Existing BA linking requires manual ownership review; do not accept arbitrary BA IDs.
                if (!$baId) {
                    $this->placementProblem('distributor_id', 'Existing BA linking requires HQ ownership verification before registration.');
                }
            }
            if (!$baId) {
                $preferredId = $this->placementMainBaId($d['preferred_placement_ba_id']);
                $trackingCentre = (string) $d['placement_tracking_centre'];
                $leg = $d['placement_leg'];
                $this->validateIgnitePlacement($sponsorId, $preferredId, $leg);
                $options = $this->getRegistrationPlacementOptions($sponsorId, $preferredId);
                $tc = collect($options['tracking_centres'])->firstWhere('value', $trackingCentre);
                $selectedSide = collect($tc['placement_sides'] ?? [])->firstWhere('value', $leg);
                if (!$selectedSide || empty($selectedSide['placement_member_id'])) {
                    $this->placementProblem('placement_leg', 'Selected placement is no longer available.');
                }
            } elseif ($existing->sponsor_id && $this->placementMainBaId($existing->sponsor_id) !== $sponsorId) {
                $this->placementProblem('sponsor_id', 'Sponsor does not match the saved BA registration.');
            }
            $role = \App\Models\Role::where('slug', 'distributor')->first() ?? \App\Models\Role::where('name', 'distributor')->first();
            if (!$role) {
                throw new \RuntimeException('Distributor role missing.');
            }
            // Persist local draft before remote registration, retaining stable user ID on retry.
            $user = DB::transaction(function () use ($d, $existing, $sponsorId, $preferredId, $trackingCentre, $leg) {
                $user = $existing ? User::whereKey($existing->id)->lockForUpdate()->firstOrFail() : new User();
                if ($user->is_registered) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['phone' => 'Already registered.']);
                }
                $user->fill([
                    'full_name' => $d['full_name'],
                    'email' => $d['email'],
                    'phone' => $d['phone'],
                    'country' => $d['country'] ?? null,
                    'password' => Hash::make($d['password']),
                    'date_of_birth' => $d['date_of_birth'],
                    'account_type' => 'distributor',
                    'is_registered' => 0,
                    'distributor_status' => 'pending',
                    'registration_step' => 6,
                    'sponsor_id' => $sponsorId,
                    'preferred_placement_ba_id' => $preferredId,
                    'placement_tracking_centre' => $trackingCentre,
                    'placement_leg' => $leg,
                    'terms_condition' => 1,
                    'location_consent_given' => $d['location_consent'],
                    'aadhaar_last4' => substr($d['encrypted_aadhaar'], -4),
                    'pan_last4' => substr(strtoupper($d['encrypted_pan']), -4),
                    'account_last4' => substr($d['encrypted_bank_account'], -4),
                ]);
                $user->save();
                DistributorProfile::updateOrCreate(['user_id' => $user->id], [
                    'encrypted_aadhaar' => encrypt($d['encrypted_aadhaar']),
                    'aadhaar_consent' => 1,
                    'aadhaar_verified' => 0,
                    'aadhaar_verified_at' => null,
                    'encrypted_pan' => encrypt(strtoupper($d['encrypted_pan'])),
                    'pan_verified' => 0,
                    'pan_verified_at' => null,
                    'encrypted_bank_account' => encrypt($d['encrypted_bank_account']),
                    'bank_verified' => 0,
                    'kyc_status' => 'pending',
                    'registration_completed' => 0,
                    'gst_in' => $d['gst_in'] ?? 'URP',
                    'company_name' => $d['company_name'] ?? null,
                    'title' => $d['title'],
                    'type_of_entity' => $d['type_of_entity'],
                    'branch_name' => $d['branch_name'],
                    'bank_holder_name' => $d['bank_holder_name'],
                    'bank_name' => $d['bank_name'],
                    'bank_ifsc' => $d['bank_ifsc'],
                    'account_type' => $d['account_type'],
                    'location_consent' => $d['location_consent'],
                    'latitude' => $d['location_consent'] ? ($d['latitude'] ?? null) : null,
                    'longitude' => $d['location_consent'] ? ($d['longitude'] ?? null) : null,
                    'location_consent_at' => $d['location_consent'] ? now() : null,
                ]);
                return $user;
            });
            if (!$user->distributor_id) {
                $partnerRef = 'IDK-ADMIN-' . $user->id;
                // A previous ambiguous attempt must be reconciled with Ignite before retry.
                $attemptKey = 'admin-ignite-registration:' . $user->id;
                if (!\Illuminate\Support\Facades\Cache::add($attemptKey, $partnerRef, now()->addDays(30))) {
                    return response()->json(['status' => false, 'message' => 'Previous Ignite registration attempt requires HQ reconciliation.', 'partner_member_ref' => $partnerRef], 409);
                }
                $result = $this->ignite->registerMember(
                    partnerMemberRef: $partnerRef,
                    sponsorBaId: $sponsorBase,
                    fullname: $user->full_name,
                    placementParent: (int) $selectedSide['placement_member_id'],
                    side: (int) $selectedSide['side'],
                );
                if ((string) ($result['code'] ?? '') !== (string) ResultCode::OK->value || empty($result['data']['ba_id'])) {
                    Log::warning('[Admin Registration] Ignite registration not confirmed', ['user_id' => $user->id, 'partner_member_ref' => $partnerRef, 'code' => $result['code'] ?? null]);
                    return response()->json(['status' => false, 'message' => 'Ignite registration not confirmed. Verify with HQ before retrying.', 'code' => $result['code'] ?? null, 'partner_member_ref' => $partnerRef], 422);
                }
                $user->update(['distributor_id' => $result['data']['ba_id']]);
                \Illuminate\Support\Facades\Cache::forget($attemptKey);
            }
            DB::transaction(function () use ($user, $role) {
                $user->update([
                    'is_registered' => 1,
                    'distributor_status' => 'pending',
                    'registration_step' => 7,
                    'registration_completed_at' => now(),
                    'accept_terms' => 1,
                    'accept_agreement' => 1,
                    'accept_code_of_conduct' => 1,
                    'otp' => null,
                    'otp_expires_at' => null,
                    'email_otp' => null,
                    'email_otp_expires_at' => null,
                    'temp_verification_token' => null,
                    'role_id' => $role->id,
                ]);
                DistributorProfile::where('user_id', $user->id)->update([
                    'registration_completed' => 1,
                    'submitted_at' => now(),
                    'terms_accepted_at' => now(),
                    'kyc_status' => 'pending',
                    'application_status' => 'submitted',
                ]);
                \App\Models\RoleUser::updateOrInsert(['user_id' => $user->id], ['role_id' => $role->id, 'created_at' => now(), 'updated_at' => now()]);
                UserNotificationSetting::updateOrCreate(['user_id' => $user->id], [
                    'email_notifications' => true,
                    'order_updates' => true,
                    'payment_alerts' => true,
                    'promotional_emails' => true,
                    'security_alerts' => true,
                ]);
            });
            return response()->json([
                'status' => true,
                'message' => 'Distributor registration submitted successfully.',
                'ba_id' => $user->distributor_id,
                'distributor_id' => $user->distributor_id,
                'kyc_status' => 'pending',
                'aadhaar_verified' => false,
                'pan_verified' => false,
                'bank_verified' => false,
                'user' => $user->fresh()->only(['id', 'full_name', 'email', 'phone', 'distributor_id', 'sponsor_id', 'preferred_placement_ba_id', 'placement_tracking_centre', 'placement_leg', 'account_type', 'registration_step', 'is_registered', 'distributor_status', 'registration_completed_at']),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->placementErrorResponse($e);
        } catch (\Throwable $e) {
            Log::error('[Admin Registration] Failed', ['exception_type' => get_class($e)]);
            return response()->json(['status' => false, 'message' => 'Unable to complete distributor registration. Check registration state before retrying.'], 503);
        } finally {
            $lock->release();
        }
    }

    private function placementMainBaId(string $baId): string
    {
        $baId = strtoupper(trim($baId));

        return preg_replace('/(?:-\d{3,})+$/', '', $baId) . '-001';
    }

    private function placementProblem(string $field, string $message, int $status = 422): never
    {
        throw \Illuminate\Validation\ValidationException::withMessages([
            $field => $message,
        ])->status($status);
    }

    private function placementErrorResponse(\Illuminate\Validation\ValidationException $e): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $e->getMessage(),
            'errors' => $e->errors(),
            'retryable' => $e->status === 503,
        ], $e->status);
    }

    private function placementNodeId(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value)) ||
            !ctype_digit((string) $value) || (int) $value <= 0
        ) {
            return null;
        }
        return (int) $value;
    }

    private function placementExactBaId(string $baId): string
    {
        $baId = strtoupper(trim($baId));
        return preg_match('/-\d{3,}$/', $baId) ? $baId : $baId . '-001';
    }

    /** Preserve the existing base-ID compatibility, without treating API errors as not found. */
    private function placementLookup(string $baId, callable $read, bool $sponsor = false): ?array
    {
        $baId = $this->placementExactBaId($baId);
        $ids = [$baId];
        if (str_ends_with($baId, '-001')) {
            $base = substr($baId, 0, -4);
            $ids = $sponsor ? [$base, $baId] : [$baId, $base];
        }
        $notFound = false;
        foreach ($ids as $id) {
            $response = $read($sponsor ? 'validateSponsor' : 'memberDetails', $id);
            $code = $response['code'] ?? null;
            if ($code === 0) {
                $data = $response['data'] ?? null;
                if (
                    !is_array($data) || !$this->placementNodeId($data['member_id'] ?? null) ||
                    !is_string($data['ba_id'] ?? null) ||
                    $this->placementExactBaId($data['ba_id']) !== $baId
                ) {
                    $this->placementProblem('preferred_placement_ba_id', 'Ignite returned an inconsistent member identity.', 503);
                }
                return $data;
            }
            if ($code === 3001) {
                $notFound = true;
                continue;
            }
            if ($code === 2001) {
                continue; // Try the other documented/legacy BA ID format.
            }
            $this->placementProblem('preferred_placement_ba_id', 'Ignite could not complete member verification.', 503);
        }
        if (!$notFound) {
            $this->placementProblem('preferred_placement_ba_id', 'Ignite did not accept the BA ID format.', 409);
        }
        return null;
    }

    /** Walk upwards first; collect IDs that can bridge hidden cross-partner parents. */
    private function placementAncestorProof(array $target, int $sponsorMemberId, callable $read): array
    {
        $ancestors = [];
        $node = $target;
        // A deep binary chain may contain multiple tracking centres per account.
        // Prefer direct ancestry over a broad tree scan, while keeping a safety cap.
        for ($hop = 0; $hop < 100; $hop++) {
            $id = $this->placementNodeId($node['member_id'] ?? null);
            if (!$id || isset($ancestors[$id])) {
                return ['state' => null, 'ancestors' => $ancestors];
            }
            $ancestors[$id] = true;
            if ($id === $sponsorMemberId) {
                return ['state' => true, 'ancestors' => $ancestors];
            }
            if (!array_key_exists('binary_parent_id', $node)) {
                break;
            }
            if ($node['binary_parent_id'] === null) {
                return ['state' => false, 'ancestors' => $ancestors];
            }
            $parentId = $this->placementNodeId($node['binary_parent_id']);
            if (!$parentId) {
                break;
            }
            if ($parentId === $sponsorMemberId) {
                return ['state' => true, 'ancestors' => $ancestors];
            }
            if (isset($ancestors[$parentId])) {
                break;
            }
            $parentBa = $node['binary_parent_ba_id'] ?? null;
            if (!is_string($parentBa) || trim($parentBa) === '') {
                $ancestors[$parentId] = true;
                break;
            }
            $parent = $this->placementLookup($parentBa, $read);
            if (!$parent || $this->placementNodeId($parent['member_id']) !== $parentId) {
                $ancestors[$parentId] = true;
                break;
            }
            $node = $parent;
        }
        return ['state' => null, 'ancestors' => $ancestors];
    }

    /** Fetch a tree page and check the returned root matches the requested member. */
    private function placementTreePage(string $baId, int $rootId, int $depth, callable $read): ?array
    {
        $ids = [$this->placementExactBaId($baId)];
        if (str_ends_with($ids[0], '-001')) {
            $ids[] = substr($ids[0], 0, -4);
        }
        foreach ($ids as $id) {
            $res = $read('binaryTree', $id, $depth);
            if (in_array($res['code'] ?? null, [3001, 2001], true)) {
                continue;
            }
            if (($res['code'] ?? null) !== 0) {
                $this->placementProblem('preferred_placement_ba_id', 'Ignite could not read the binary network.', 503);
            }
            $rows = $res['data']['rows'] ?? null;
            if (
                !is_array($rows) || !$rows || !is_array($rows[0] ?? null) ||
                $this->placementNodeId($rows[0]['member_id'] ?? null) !== $rootId ||
                (int) ($rows[0]['level'] ?? -1) !== 0
            ) {
                $this->placementProblem('preferred_placement_ba_id', 'Ignite returned an inconsistent tree root.', 503);
            }
            return $rows;
        }
        return null;
    }

    /** Search accessible branches, five levels per page. Unknown != outside network. */
    private function placementNetworkProof(string $sponsorId, int $sponsorMemberId, array $ancestors, callable $read): array
    {
        $queue = [[$sponsorId, $sponsorMemberId]];
        $visited = [];
        $known = [];
        $incomplete = false;
        for ($index = 0; $index < count($queue); $index++) {
            [$ba, $root] = $queue[$index];
            if (isset($visited[$root])) {
                continue;
            }
            $visited[$root] = true;
            $rows = $this->placementTreePage($ba, $root, 5, $read);
            if ($rows === null) {
                $incomplete = true;
                continue;
            }
            $page = [];
            $children = [];
            $match = false;
            foreach ($rows as $row) {
                $id = $this->placementNodeId($row['member_id'] ?? null);
                $level = $row['level'] ?? null;
                if (!$id || !is_numeric($level) || (int) $level < 0 || (int) $level > 5 || isset($page[$id])) {
                    $this->placementProblem('preferred_placement_ba_id', 'Ignite returned an inconsistent tree page.', 503);
                }
                $page[$id] = $row;
                $known[$id] = $row;
                if (isset($ancestors[$id])) {
                    $match = true;
                }
                foreach (['left', 'right'] as $direction) {
                    $far = $this->placementNodeId($row['far_' . $direction . '_id'] ?? null);
                    if ($far && isset($ancestors[$far])) {
                        $match = true;
                    }
                }
            }
            foreach ($page as $id => $row) {
                if ($id === $root) {
                    continue;
                }
                $parent = $this->placementNodeId($row['binary_parent_id'] ?? null);
                $side = (int) ($row['binary_side'] ?? 0);
                if (
                    !$parent || !isset($page[$parent]) || !in_array($side, [1, 2], true) ||
                    (int) $page[$parent]['level'] + 1 !== (int) $row['level'] || isset($children[$parent][$side])
                ) {
                    $this->placementProblem('preferred_placement_ba_id', 'Ignite returned inconsistent binary links.', 503);
                }
                $children[$parent][$side] = $id;
            }
            if ($match) {
                return ['state' => true, 'rows' => $known];
            }
            foreach ($page as $id => $row) {
                // Only a boundary with no descendants is safely complete.
                $hasUnread = false;
                foreach ([1 => 'left', 2 => 'right'] as $side => $direction) {
                    $key = 'far_' . $direction . '_id';
                    if (
                        !array_key_exists($key, $row) ||
                        ($row[$key] !== null && !isset($children[$id][$side]))
                    ) {
                        $hasUnread = true;
                    }
                }
                if (!$hasUnread) {
                    continue;
                }
                $nodeBa = $row['ba_id'] ?? null;
                if ($id === $root || (int) $row['level'] < 5 || !is_string($nodeBa) || trim($nodeBa) === '') {
                    $incomplete = true;
                    continue;
                }
                $queue[] = [$nodeBa, $id];
            }
        }
        return ['state' => $incomplete ? null : false, 'rows' => $known];
    }

    private function getRegistrationPlacementOptions(string $sponsorId, string $preferredId): array
    {
        $sponsorId = $this->placementMainBaId($sponsorId);
        $preferredId = $this->placementMainBaId($preferredId);
        $calls = 0;
        $start = microtime(true);
        $memo = [];
        $read = function (string $method, string $baId, ?int $depth = null) use (&$calls, &$memo, $start): array {
            $key = $method . '|' . $baId . '|' . ($depth ?? '');
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            // Check the budget before starting each upstream call. An in-flight
            // Ignite request can still run until the SDK's own timeout.
            if ($calls >= 160 || microtime(true) - $start >= 45) {
                Log::warning('[Placement] Network search budget exhausted', [
                    'calls' => $calls,
                    'elapsed_seconds' => round(microtime(true) - $start, 2),
                    'next_method' => $method,
                ]);
                $this->placementProblem('preferred_placement_ba_id', 'Network verification reached its search limit. Membership is not confirmed. Contact support to verify this placement.', 409);
            }
            $calls++;
            try {
                return $memo[$key] = $depth === null
                    ? $this->ignite->{$method}($baId)
                    : $this->ignite->{$method}($baId, $depth);
            } catch (\Throwable $e) {
                Log::warning('[Placement] Ignite read failed', ['method' => $method]);
                $this->placementProblem('preferred_placement_ba_id', 'Ignite is temporarily unavailable. Please retry placement verification.', 503);
            }
        };

        $sponsor = $this->placementLookup($sponsorId, $read, true);
        // dd($sponsor);
        if (!$sponsor) {
            $this->placementProblem('sponsor_id', 'Invalid sponsor ID.');
        }
        $sponsorMemberId = (int) $sponsor['member_id'];
        $preferred = $this->placementLookup($preferredId, $read);
        // validateSponsor identifies outside-partner main accounts without granting tree access.
        $identity = $preferred ?? ($preferredId === $sponsorId ? $sponsor : $this->placementLookup($preferredId, $read, true));
        if (!$identity) {
            $this->placementProblem('preferred_placement_ba_id', 'Preferred distributor could not be identified.');
        }
        $targetId = (int) $identity['member_id'];
        $proof = $targetId === $sponsorMemberId
            ? ['state' => true, 'ancestors' => [$targetId => true]]
            : ($preferred ? $this->placementAncestorProof($preferred, $sponsorMemberId, $read) : ['state' => null, 'ancestors' => [$targetId => true]]);
        $known = [];
        if ($proof['state'] === null) {
            $search = $this->placementNetworkProof($sponsorId, $sponsorMemberId, $proof['ancestors'], $read);
            $proof['state'] = $search['state'];
            $known = $search['rows'];
        }
        if ($proof['state'] === false) {
            $this->placementProblem('preferred_placement_ba_id', 'Distributor is not within the sponsor binary network.');
        }
        if ($proof['state'] !== true) {
            $this->placementProblem('preferred_placement_ba_id', 'Network membership cannot be determined with the available Ignite access. Contact support.', 409);
        }

        // Discover TCs 001/002/003. The root's immediate children are 002/003,
        // including external rows whose BA IDs are hidden by Ignite.
        $tcRows = [];
        $main = $preferred ?? ($known[$targetId] ?? null);
        if ($main) {
            $tcRows['001'] = $main;
        }
        $base = substr($preferredId, 0, -4);
        $page = $preferred ? $this->placementTreePage($preferredId, $targetId, 1, $read) : null;
        foreach (array_merge(array_values($known), $page ?? []) as $row) {
            $id = $this->placementNodeId($row['member_id'] ?? null);
            if ($id === $targetId) {
                $tcRows['001'] = $row;
            }
            if ($this->placementNodeId($row['binary_parent_id'] ?? null) !== $targetId) {
                continue;
            }
            $tc = match ((int) ($row['binary_side'] ?? 0)) {
                1 => '002',
                2 => '003',
                default => null
            };
            if ($tc === null || !$id) {
                continue;
            }
            if (!empty($row['ba_id']) && $this->placementExactBaId($row['ba_id']) !== $base . '-' . $tc) {
                continue;
            }
            if (isset($tcRows[$tc]) && (int) $tcRows[$tc]['member_id'] !== $id) {
                $this->placementProblem('preferred_placement_ba_id', 'Tracking centre changed during verification. Please retry.', 503);
            }
            $tcRows[$tc] = $row;
        }
        if ($preferred) {
            foreach (['002' => 1, '003' => 2] as $tc => $side) {
                if (isset($tcRows[$tc])) {
                    continue;
                }
                $member = $this->placementLookup($base . '-' . $tc, $read);
                if ($member && $this->placementNodeId($member['binary_parent_id'] ?? null) === $targetId && (int) ($member['binary_side'] ?? 0) === $side) {
                    $tcRows[$tc] = $member;
                }
            }
        }

        $trackingCentres = [];
        foreach (['001', '002', '003'] as $tc) {
            if (!isset($tcRows[$tc])) {
                continue;
            }
            $member = $tcRows[$tc];
            $memberId = $this->placementNodeId($member['member_id'] ?? null);
            $sides = [];
            foreach ([1 => 'left', 2 => 'right'] as $side => $direction) {
                $key = 'far_' . $direction . '_id';
                if (!array_key_exists($key, $member)) {
                    continue; // Missing data is not a free slot.
                }
                $far = $member[$key];
                $parentId = $this->placementNodeId($far);
                $parentBa = $member['far_' . $direction . '_ba_id'] ?? null;
                if ($far === null) {
                    if ($tc === '001') {
                        continue; // Main TC cannot directly accept new placements.
                    }
                    $parentId = $memberId;
                    $parentBa = $member['ba_id'] ?? null;
                }
                if (
                    !$parentId || ($tc === '001' && $parentId === $memberId) ||
                    (is_string($parentBa) && str_ends_with($parentBa, '-001'))
                ) {
                    continue;
                }
                $sides[] = [
                    'label' => ucfirst($direction),
                    'value' => $direction,
                    'side' => $side,
                    'placement_member_id' => $parentId,
                    'placement_ba_id' => $parentBa,
                    'available' => true,
                    'availability_status' => 'candidate',
                ];
            }
            if ($sides) {
                $trackingCentres[] = [
                    'label' => 'TC-' . $tc,
                    'value' => $tc,
                    'ba_id' => $base . '-' . $tc,
                    'placement_sides' => $sides,
                ];
            }
        }
        if (!$trackingCentres) {
            $this->placementProblem('preferred_placement_ba_id', 'Network membership verified, but no placement candidates could be confirmed. Contact support.', 409);
        }
        $sponsorName = $sponsor['fullname_masked'] ?? null;
        $name = $preferredId === $sponsorId ? $sponsorName : ($identity['fullname_masked'] ?? null);
        if (!$name) {
            $local = User::whereIn('distributor_id', [$preferredId, $base])->first();
            if ($local && $local->full_name) {
                $name = implode(' ', array_map(static fn($part) => mb_substr($part, 0, 1) . '***', preg_split('/\s+/u', trim($local->full_name), -1, PREG_SPLIT_NO_EMPTY)));
            }
        }
        return [
            'sponsor_id' => $sponsorId,
            'preferred_placement_ba_id' => $preferredId,
            'fullname_masked' => $sponsorName,
            'distributor_name' => $name,
            'is_in_sponsor_network' => true,
            'placement_availability' => 'candidate',
            'tracking_centres' => $trackingCentres,
        ];
    }

    private function validateIgnitePlacement(
        string $sponsorId,
        string $preferredId,
        string $placementLeg
    ): array {

        // Remove TC suffix from BA IDs
        $sponsorBaId = preg_replace(
            '/(?:-\d{3,})+$/',
            '',
            strtoupper(trim($sponsorId))
        );

        $placementBaId = preg_replace(
            '/(?:-\d{3,})+$/',
            '',
            strtoupper(trim($preferredId))
        );

        // Left = 1, Right = 2
        $side = match ($placementLeg) {
            'left'  => 1,
            'right' => 2,
            default => throw \Illuminate\Validation\ValidationException::withMessages([
                'placement_leg' => 'Invalid placement side.',
            ]),
        };

        try {
            $response = $this->ignite->validatePlacement(
                $sponsorBaId,
                $placementBaId,
                $side
            );

            Log::info('[Ignite][ValidatePlacement]', [
                'sponsor_ba_id'   => $sponsorBaId,
                'placement_ba_id' => $placementBaId,
                'side'            => $side,
                'response'        => $response,
            ]);
        } catch (\Throwable $e) {

            Log::error('[Ignite][ValidatePlacement] Failed', [
                'error' => $e->getMessage(),
            ]);

            $this->placementProblem(
                'preferred_placement_ba_id',
                'Unable to validate placement. Please try again.',
                503
            );
        }

        if (($response['code'] ?? null) !== ResultCode::OK->value) {

            $this->placementProblem(
                'preferred_placement_ba_id',
                ($response['msg'] ?? '') ?: 'Invalid placement selection.',
                in_array($response['code'] ?? null, [1001, 1002, 1003], true)
                    ? 503
                    : 422
            );
        }

        return $response;
    }


    // public function updateCancelReturnAllowed(
    //     Request $request,
    //     OrderLine $orderLine
    // ) {
    //     $validator = Validator::make($request->all(), [
    //         'is_cancel_return_allowed' => 'required|boolean',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Validation failed.',
    //             'errors'  => $validator->errors(),
    //         ], 422);
    //     }

    //     $orderLine->update([
    //         'is_cancel_return_allowed' => $request->boolean(
    //             'is_cancel_return_allowed'
    //         ),
    //     ]);

    //     return response()->json([
    //         'success' => true,
    //         'message' => $request->boolean('is_cancel_return_allowed')
    //             ? 'Cancel/return option activated successfully.'
    //             : 'Cancel/return option deactivated successfully.',
    //         'data' => [
    //             'order_line_id' => $orderLine->id,
    //             'is_cancel_return_allowed' => (bool) $orderLine->is_cancel_return_allowed,
    //         ],
    //     ]);
    // }

    public function updateCancelReturnAllowed(Request $request, string $orderrefrence)
    {
        $validator = Validator::make($request->all(), [
            'is_cancel_return_allowed' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $order = Order::where('order_reference', $orderrefrence)->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found.',
            ], 404);
        }

        $value = $request->boolean('is_cancel_return_allowed');

        DB::transaction(function () use ($order, $value) {

            // Update order
            $order->update([
                'is_cancel_return_allowed' => $value,
            ]);

            // Update all order lines under this order
            $order->lines()->update([
                'is_cancel_return_allowed' => $value,
            ]);
        });

        $order->refresh();

        return response()->json([
            'success' => true,
            'message' => $value
                ? 'Cancel/return option activated successfully.'
                : 'Cancel/return option deactivated successfully.',
            'data' => [
                'order_id' => $order->id,
                'is_cancel_return_allowed' => (bool) $order->is_cancel_return_allowed,
                'order_lines_updated' => $order->lines()->count(),
            ],
        ]);
    }
}
