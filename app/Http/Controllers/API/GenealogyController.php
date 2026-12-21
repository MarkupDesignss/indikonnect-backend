<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Sdks\Partner\IgniteClient;
use App\Sdks\Partner\ResultCode;

class GenealogyController extends Controller
{
    protected IgniteClient $ignite;

    public function __construct(IgniteClient $ignite)
    {
        $this->ignite = $ignite;
    }

    // public function tree(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     // Normalize -001 (in case user.distributor_id is -002/-003)
    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);

    //     $depth = min(max((int) $request->input('depth', 3), 1), 5);

    //     // 1) Fetch binary tree from Ignite
    //     $response = $this->ignite->binaryTree($mainBaId, $depth);

    //     if ($response['code'] !== ResultCode::OK->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $response['msg'] ?? 'Failed to fetch binary tree',
    //             'code'    => $response['code'],
    //         ], 422);
    //     }

    //     $rows = $response['data']['rows'] ?? [];

    //     // Root node (level 0)
    //     $root = collect($rows)->firstWhere('level', 0);

    //     // 2) Volumes come from memberDetails, NOT binaryTree rows
    //     $member     = $this->fetchMemberDetails($mainBaId);
    //     $leftVolume  = (float) ($member['cv_left']  ?? 0) + (float) ($member['floating_cv_left']  ?? 0);
    //     $rightVolume = (float) ($member['cv_right'] ?? 0) + (float) ($member['floating_cv_right'] ?? 0);

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'root'             => $root,
    //             'rows'             => $rows,
    //             'left_volume'      => number_format($leftVolume, 4, '.', ''),
    //             'right_volume'     => number_format($rightVolume, 4, '.', ''),
    //             'weaker_leg'       => $this->getWeakerLeg($leftVolume, $rightVolume),
    //             'depth'            => $depth,
    //             'total_nodes'      => count($rows),
    //             'cv_settled_left'  => $member['cv_left']           ?? '0.0000',
    //             'cv_settled_right' => $member['cv_right']          ?? '0.0000',
    //             'cv_floating_left' => $member['floating_cv_left']  ?? '0.0000',
    //             'cv_floating_right'=> $member['floating_cv_right'] ?? '0.0000',
    //         ],
    //     ]);
    // }

    /**
     * Get the binary tree for the authenticated distributor.
     *
     * Retrieves the binary tree from Ignite using the distributor's BA ID.
     * Supports an optional `depth` query parameter (default 3, max 5).
     *
     * Enriches each row with the member's full_name from:
     *   1. Local `users` table (for this partner's members)
     *   2. Ignite pendingPlacements (for referrals not yet in local DB)
     *   3. Fallback: "Ignite Member"
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    // public function tree(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    //     $depth    = min(max((int) $request->input('depth', 3), 1), 5);

    //     // 1) Fetch binary tree from Ignite
    //     $response = $this->ignite->binaryTree($mainBaId, $depth);

    //     if (($response['code'] ?? null) !== ResultCode::OK->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $response['msg'] ?? 'Failed to fetch binary tree',
    //             'code'    => $response['code'],
    //         ], 422);
    //     }

    //     $rows = $response['data']['rows'] ?? [];

    //     // 2) Enrich every row with full_name
    //     $rows = $this->enrichTreeRowsWithNames($rows, $mainBaId);

    //     // 3) Root node (level 0)
    //     $root = collect($rows)->firstWhere('level', 0);

    //     // 4) Volumes from memberDetails (unchanged)
    //     $member      = $this->fetchMemberDetails($mainBaId);
    //     $leftVolume  = (float) ($member['cv_left'] ?? 0) + (float) ($member['floating_cv_left'] ?? 0);
    //     $rightVolume = (float) ($member['cv_right'] ?? 0) + (float) ($member['floating_cv_right'] ?? 0);

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'root'              => $root,
    //             'rows'              => $rows,
    //             'left_volume'       => number_format($leftVolume, 4, '.', ''),
    //             'right_volume'      => number_format($rightVolume, 4, '.', ''),
    //             'weaker_leg'        => $this->getWeakerLeg($leftVolume, $rightVolume),
    //             'depth'             => $depth,
    //             'total_nodes'       => count($rows),
    //             'cv_settled_left'   => $member['cv_left']           ?? '0.0000',
    //             'cv_settled_right'  => $member['cv_right']          ?? '0.0000',
    //             'cv_floating_left'  => $member['floating_cv_left']  ?? '0.0000',
    //             'cv_floating_right' => $member['floating_cv_right'] ?? '0.0000',
    //         ],
    //     ]);
    // }

    public function tree(Request $request)
    {
        $user = Auth::user();

        if (!$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        $mainBaId = $this->normalizeMainBaId($user->distributor_id);
        $depth    = min(max((int) $request->input('depth', 3), 1), 5);

        $response = $this->ignite->binaryTree($mainBaId, $depth);

        if (($response['code'] ?? null) !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Failed to fetch binary tree',
                'code'    => $response['code'],
            ], 422);
        }

        $rows = $response['data']['rows'] ?? [];

        $rows = $this->enrichTreeRowsWithNames($rows, $mainBaId);

        //  ADD THIS LINE — TC label add karo
        $rows = $this->addTcLabels($rows);

        $rows = $this->addTreeExpansionTokens(
            $rows,
            $user,
            $mainBaId,
            0
        );

        $root = collect($rows)->firstWhere('level', 0);

        if ($root) {
            $root['display_ba_id'] = preg_replace('/-\d{3,}(-\d{3,})*$/', '', $root['ba_id'] ?? '');
        }

        $member      = $this->fetchMemberDetails($mainBaId);
        $leftVolume  = (float) ($member['cv_left'] ?? 0) + (float) ($member['floating_cv_left'] ?? 0);
        $rightVolume = (float) ($member['cv_right'] ?? 0) + (float) ($member['floating_cv_right'] ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'root'              => $root,
                'rows'              => $rows,
                'left_volume'       => number_format($leftVolume, 4, '.', ''),
                'right_volume'      => number_format($rightVolume, 4, '.', ''),
                'weaker_leg'        => $this->getWeakerLeg($leftVolume, $rightVolume),
                'depth'             => $depth,
                'total_nodes'       => count($rows),
                'cv_settled_left'   => $member['cv_left']           ?? '0.0000',
                'cv_settled_right'  => $member['cv_right']          ?? '0.0000',
                'cv_floating_left'  => $member['floating_cv_left']  ?? '0.0000',
                'cv_floating_right' => $member['floating_cv_right'] ?? '0.0000',
            ],
        ]);
    }

    /**
     * Add tc_label (TC-001, TC-002, ...) to each binary-tree row.
     * Baaki fields ko touch nahi karta — sirf 2 naye field add karta hai.
     *
     *   AIA1675197-001         -> TC-001
     *   AIA1675197-002         -> TC-002
     *   AIA1675197-001-019     -> TC-019
     *   AIA8929708-001         -> TC-001
     *   AIA2325349-002         -> TC-002
     */
    private function addTcLabels(array $rows): array
    {
        foreach ($rows as &$row) {
            $baId = $row['ba_id'] ?? null;

            if (!$baId) {
                $row['tc_label']     = null;
                $row['tc_sequence']  = null;
                continue;
            }

            // Last 3+ digit segment = TC number
            if (preg_match('/-(\d{3,})$/', $baId, $m)) {
                $seq = (int) $m[1];
                $row['tc_label']    = sprintf('TC-%03d', $seq);
                $row['tc_sequence'] = $seq;
            } else {
                $row['tc_label']    = null;
                $row['tc_sequence'] = null;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Get the direct children (left and right) of a specific node.
     *
     * Lazy-load friendly: accepts `ba_id` directly (preferred) OR `userId`
     * (fallback, looks up local User.distributor_id).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|null  $userId
     * @return \Illuminate\Http\JsonResponse
     */
    public function children(Request $request, ?int $userId = null)
    {
        $authUser = Auth::user();

        if (!$authUser->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        // Preferred: ba_id from query/body
        $baId = $request->input('ba_id');

        // Fallback: local userId → distributor_id
        if (!$baId && $userId) {
            $targetUser = User::find($userId);
            $baId = $targetUser?->distributor_id;
        }

        if (!$baId) {
            return response()->json([
                'success' => false,
                'message' => 'Either ba_id or a valid userId with Ignite registration is required.',
            ], 422);
        }

        $baId = $this->normalizeMainBaId($baId);

        // Fetch depth-1 binary tree from Ignite
        $response = $this->ignite->binaryTree($baId, 1);

        if ($response['code'] !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Failed to fetch children',
                'code'    => $response['code'],
            ], 422);
        }

        $rows = $response['data']['rows'] ?? [];
        $children = collect($rows)->where('level', 1)->values();

        $left  = $children->firstWhere('binary_side', 1);
        $right = $children->firstWhere('binary_side', 2);

        return response()->json([
            'success' => true,
            'data' => [
                'ba_id'  => $baId,
                'left'   => $left,
                'right'  => $right,
                'left_available'  => $left  === null,
                'right_available' => $right === null,
                'userId' => $userId,
            ],
        ]);
    }

    /**
     * Search for a distributor by BA ID within the authenticated user's downline.
     *
     * Scoped to the unilevel tree (max 3 levels per Ignite).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function search(Request $request)
    {
        $user = Auth::user();

        if (!$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        $query = trim((string) $request->input('query'));

        if (strlen($query) < 2) {
            return response()->json([
                'success' => false,
                'message' => 'Query must be at least 2 characters.',
            ], 422);
        }

        $mainBaId = $this->normalizeMainBaId($user->distributor_id);

        $response = $this->ignite->unilevelTree($mainBaId, 3);

        if ($response['code'] !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Search failed',
                'code'    => $response['code'],
            ], 422);
        }

        $rows = $response['data']['rows'] ?? [];

        $results = collect($rows)
            ->filter(function ($row) use ($query) {
                $haystack = ($row['ba_id'] ?? '') . ' ' . ($row['name'] ?? '');
                return stripos($haystack, $query) !== false;
            })
            ->values()
            ->take(20);

        return response()->json([
            'success'      => true,
            'data'         => $results,
            'total'        => $results->count(),
            'search_scope' => 'up to 3 levels deep (Ignite limit)',
        ]);
    }

    /**
     * Get a flat list of the authenticated user's unilevel downline.
     * Enriches Ignite data with local user details (name, status, rank).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    // public function downlineList(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    //     $depth    = min(max((int) $request->input('depth', 3), 1), 3);

    //     $response = $this->ignite->unilevelTree($mainBaId, $depth);

    //     if (($response['code'] ?? null) !== ResultCode::OK->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $response['msg'] ?? 'Failed to fetch downline',
    //             'code'    => $response['code'] ?? null,
    //         ], 422);
    //     }

    //     $rows = $response['data']['rows'] ?? [];

    //     // Fetch Ignite Pending Placements (to get real names for missing local users)
    //     $igniteNames = [];
    //     try {
    //         $pendingResp = $this->ignite->pendingPlacements($mainBaId);
    //         if (($pendingResp['code'] ?? null) === ResultCode::OK->value) {
    //             $pendingRows = $pendingResp['data']['rows'] ?? [];
    //             foreach ($pendingRows as $pRow) {
    //                 if (!empty($pRow['ba_id']) && !empty($pRow['fullname'])) {
    //                     $igniteNames[$pRow['ba_id']] = $pRow['fullname'];
    //                 }
    //             }
    //         }
    //     } catch (\Throwable $e) {
    //         // Ignore if pendingPlacements fails
    //     }

    //     $downlines = collect($rows)->map(function ($row) use ($igniteNames) {
    //         if ((int) ($row['level'] ?? 0) === 0) {
    //             return null;
    //         }

    //         $baId = $row['ba_id'] ?? null;
    //         $localUser = $baId ? User::where('distributor_id', $baId)->first() : null;
    //         $memberDetails = $baId ? $this->fetchMemberDetails($baId) : [];

    //         // Try Local DB Name -> Ignite Pending Name -> Fallback
    //         $name = $localUser?->full_name
    //             ?? ($igniteNames[$baId] ?? null)
    //             ?? 'Unknown Member';

    //         return [
    //             'member_id'       => $row['member_id'] ?? null,
    //             'ba_id'           => $baId,
    //             'full_name'       => $name,
    //             'email'           => $localUser?->email ?? null,
    //             'phone'           => $localUser?->phone ?? null,
    //             'joined_at'       => $localUser?->created_at?->format('d/m/Y') ?? null,
    //             'rank_no'         => $memberDetails['rank_no'] ?? 0,
    //             'status'          => ucfirst($memberDetails['membership_status'] ?? 'Inactive'),
    //             'level'           => $row['level'] ?? null,
    //             'binary_side'     => $row['binary_side'] ?? null,
    //             'cv_left'         => $row['cv_left'] ?? '0.0000',
    //             'cv_right'        => $row['cv_right'] ?? '0.0000',
    //             'floating_cv_left' => $row['floating_cv_left'] ?? '0.0000',
    //             'floating_cv_right' => $row['floating_cv_right'] ?? '0.0000',
    //         ];
    //     })->filter()->values();

    //     return response()->json([
    //         'success' => true,
    //         'data'    => $downlines,
    //         'total'   => $downlines->count(),
    //     ]);
    // }

     public function downlineList(Request $request)
    {
        $startedAt = microtime(true);

        $user = Auth::user();

        if (!$user || !$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        $mainBaId = $this->normalizeMainBaId(
            $user->distributor_id
        );

        $depth = min(
            max((int) $request->input('depth', 3), 1),
            3
        );

        Log::info('[Ignite][Downline] API Started', [
            'ba_id' => $mainBaId,
            'depth' => $depth,
        ]);

        /*
        |--------------------------------------------------------------------------
        | 1. Fetch Unilevel Tree
        |--------------------------------------------------------------------------
        */

        $treeStart = microtime(true);

        $response = $this->ignite->unilevelTree(
            $mainBaId,
            $depth
        );

        $treeSeconds = microtime(true) - $treeStart;

        if (($response['code'] ?? null) !== ResultCode::OK->value) {

            Log::error('[Ignite][Downline] Unilevel Tree Failed', [
                'ba_id' => $mainBaId,
                'code' => $response['code'] ?? null,
                'message' => $response['msg'] ?? null,
                'seconds' => round($treeSeconds, 4),
            ]);

            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Failed to fetch downline',
                'code' => $response['code'] ?? null,
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | 2. Remove Root Member
        |--------------------------------------------------------------------------
        */

        $rows = collect($response['data']['rows'] ?? [])
            ->filter(function ($row) {
                return (int) ($row['level'] ?? 0) !== 0;
            })
            ->values();

        Log::info('[Ignite][Downline] Unilevel Tree Response', [
            'ba_id' => $mainBaId,
            'total_members' => $rows->count(),
            'seconds' => round($treeSeconds, 4),
            'available_fields' => array_keys($rows->first() ?? []),
        ]);

        /*
        |--------------------------------------------------------------------------
        | 3. Fetch All Local Users in Single Query
        |--------------------------------------------------------------------------
        */

        $dbStart = microtime(true);

        $baIds = $rows->pluck('ba_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $localUsers = collect();

        if (!empty($baIds)) {

            $localUsers = User::whereIn('distributor_id', $baIds)
                ->get([
                    'id',
                    'distributor_id',
                    'full_name',
                    'email',
                    'phone',
                    'created_at',
                ])
                ->keyBy('distributor_id');
        }

        $dbSeconds = microtime(true) - $dbStart;

        /*
        |--------------------------------------------------------------------------
        | 4. Identify Missing Local Member Names
        |--------------------------------------------------------------------------
        */

        $missingBaIds = collect($baIds)
            ->filter(function ($baId) use ($localUsers) {

                $localUser = $localUsers->get($baId);

                return !$localUser ||
                    $localUser->full_name === null;

            })
            ->values();

        /*
        |--------------------------------------------------------------------------
        | 5. Pending Placements Only If Required
        |--------------------------------------------------------------------------
        */

        $igniteNames = [];
        $pendingSeconds = 0;
        $pendingApiCalled = false;

        if ($missingBaIds->isNotEmpty()) {

            $pendingStart = microtime(true);
            $pendingApiCalled = true;

            try {

                $pendingResp = $this->ignite->pendingPlacements(
                    $mainBaId
                );

                if (
                    ($pendingResp['code'] ?? null) ===
                    ResultCode::OK->value
                ) {

                    foreach (
                        $pendingResp['data']['rows'] ?? [] as $pRow
                    ) {

                        if (
                            !empty($pRow['ba_id']) &&
                            !empty($pRow['fullname'])
                        ) {
                            $igniteNames[$pRow['ba_id']] =
                                $pRow['fullname'];
                        }
                    }
                }

            } catch (\Throwable $e) {

                Log::warning('[Ignite][Downline] Pending Placements Failed', [
                    'ba_id' => $mainBaId,
                    'error' => $e->getMessage(),
                ]);
            }

            $pendingSeconds = microtime(true) - $pendingStart;
        }

        /*
        |--------------------------------------------------------------------------
        | 6. Prepare Member Details
        |--------------------------------------------------------------------------
        */

        $memberDetailsMap = [];

        $memberDetailsCalls = 0;
        $treeDetailsUsed = 0;
        $repeatedCallsSkipped = 0;
        $memberDetailsSeconds = 0;

        $processingStart = microtime(true);

        $downlines = $rows->map(function ($row) use (
            $localUsers,
            $igniteNames,
            &$memberDetailsMap,
            &$memberDetailsCalls,
            &$treeDetailsUsed,
            &$repeatedCallsSkipped,
            &$memberDetailsSeconds
        ) {

            $baId = $row['ba_id'] ?? null;

            $localUser = $baId
                ? $localUsers->get($baId)
                : null;

            $memberDetails = [];

            /*
            |--------------------------------------------------------------------------
            | Use Tree Data If Rank and Status Are Available
            |--------------------------------------------------------------------------
            */

            if (
                isset($row['rank_no']) &&
                isset($row['membership_status']) &&
                $row['membership_status'] !== ''
            ) {

                $memberDetails = [
                    'rank_no' => $row['rank_no'],
                    'membership_status' => $row['membership_status'],
                ];

                $treeDetailsUsed++;

            } elseif ($baId) {

                /*
                |--------------------------------------------------------------------------
                | Avoid Duplicate Member Details Calls Within Same Request
                |--------------------------------------------------------------------------
                */

                if (array_key_exists($baId, $memberDetailsMap)) {

                    $memberDetails = $memberDetailsMap[$baId];

                    $repeatedCallsSkipped++;

                } else {

                    $memberStart = microtime(true);

                    $memberDetailsCalls++;

                    // Existing helper and its caching remain unchanged.
                    $memberDetails = $this->fetchMemberDetails(
                        $baId
                    );

                    $duration = microtime(true) - $memberStart;

                    $memberDetailsSeconds += $duration;

                    $memberDetailsMap[$baId] = $memberDetails;

                    // Log only slow member lookups.
                    if ($duration >= 0.1) {

                        Log::info('[Ignite][Downline] Slow Member Lookup', [
                            'ba_id' => $baId,
                            'seconds' => round($duration, 4),
                            'rank_no' => $memberDetails['rank_no'] ?? null,
                            'membership_status' =>
                                $memberDetails['membership_status'] ?? null,
                        ]);
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Member Name
            |--------------------------------------------------------------------------
            */

            $name = $localUser?->full_name
                ?? ($igniteNames[$baId] ?? null)
                ?? 'Unknown Member';

            /*
            |--------------------------------------------------------------------------
            | Existing Response Structure
            |--------------------------------------------------------------------------
            */

            return [
                'member_id' => $row['member_id'] ?? null,

                'ba_id' => $baId,

                'full_name' => $name,

                'email' => $localUser?->email ?? null,

                'phone' => $localUser?->phone ?? null,

                'joined_at' =>
                    $localUser?->created_at?->format('d/m/Y') ?? null,

                'rank_no' =>
                    $memberDetails['rank_no'] ?? 0,

                'status' => ucfirst(
                    $memberDetails['membership_status'] ?? 'Inactive'
                ),

                'level' => $row['level'] ?? null,

                'binary_side' => $row['binary_side'] ?? null,

                'cv_left' => $row['cv_left'] ?? '0.0000',

                'cv_right' => $row['cv_right'] ?? '0.0000',

                'floating_cv_left' =>
                    $row['floating_cv_left'] ?? '0.0000',

                'floating_cv_right' =>
                    $row['floating_cv_right'] ?? '0.0000',
            ];

        })->values();

        /*
        |--------------------------------------------------------------------------
        | 7. API Performance Summary
        |--------------------------------------------------------------------------
        */

        Log::info('[Ignite][Downline] API Performance Summary', [
            'ba_id' => $mainBaId,

            'depth' => $depth,

            'total_members' => $downlines->count(),

            'unique_ba_ids' => count($baIds),

            'local_users_found' => $localUsers->count(),

            'missing_local_members' => $missingBaIds->count(),

            'total_db_queries' => empty($baIds) ? 0 : 1,

            'pending_api_called' => $pendingApiCalled,

            'member_details_calls' => $memberDetailsCalls,

            'tree_details_used' => $treeDetailsUsed,

            'repeated_calls_skipped' => $repeatedCallsSkipped,

            'unilevel_tree_seconds' => round($treeSeconds, 4),

            'database_seconds' => round($dbSeconds, 4),

            'pending_placements_seconds' => round($pendingSeconds, 4),

            'member_details_seconds' => round(
                $memberDetailsSeconds,
                4
            ),

            'processing_seconds' => round(
                microtime(true) - $processingStart,
                4
            ),

            'total_api_seconds' => round(
                microtime(true) - $startedAt,
                4
            ),

            'memory_usage_mb' => round(
                memory_get_usage(true) / 1024 / 1024,
                2
            ),
        ]);

        return response()->json([
            'success' => true,
            'data' => $downlines,
            'total' => $downlines->count(),
        ]);
    }

    /**
     * Get pending placements for the authenticated sponsor.
     *
     * Includes slot availability info (far_left/far_right free or not)
     * so the frontend can show "Left slot free / Right occupied".
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function pendingPlacements(Request $request)
    {
        $user = Auth::user();

        if (!$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        $mainBaId = $this->normalizeMainBaId($user->distributor_id);

        $response = $this->ignite->pendingPlacements($mainBaId);

        if (($response['code'] ?? null) !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Failed to fetch pending placements',
                'code'    => $response['code'] ?? null,
            ], 422);
        }

        $rows = $response['data']['rows'] ?? [];

        $treeResp = $this->ignite->binaryTree($mainBaId, 1);

        if (($treeResp['code'] ?? null) !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $treeResp['msg'] ?? 'Failed to read binary tree for slot availability',
                'code'    => $treeResp['code'] ?? null,
            ], 422);
        }

        $root = collect($treeResp['data']['rows'] ?? [])->firstWhere('level', 0);

        $slots = [
            'far_left_ba_id'  => $root['far_left_ba_id']  ?? null,
            'far_right_ba_id' => $root['far_right_ba_id'] ?? null,
            'left_available'  => empty($root['far_left_ba_id']),
            'right_available' => empty($root['far_right_ba_id']),
        ];

        return response()->json([
            'success' => true,
            'data'    => $rows,
            'total'   => count($rows),
            'slots'   => $slots,
        ]);
    }

    /**
     * Set the binary placement for a downline.
     *
     * Uses memberDetails().far_left_id / far_right_id (integers) instead of
     * binaryTree().far_left_ba_id / far_right_ba_id, because the latter are
     * null for outsiders (members belonging to another partner or the
     * Ignite world plan) while the member_id form is always populated.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function setPlacement(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ba_id' => 'required|string',
            'side'  => 'required|in:1,2',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $user = Auth::user();
        if (!$user->distributor_id) {
            return response()->json(['success' => false, 'message' => 'Not registered on Ignite'], 422);
        }

        $mainBaId = $this->normalizeMainBaId($user->distributor_id);
        $side     = (int) $request->side;

        $member = $this->fetchMemberDetails($mainBaId);

        $slotKey = $side === 1 ? 'far_left_id' : 'far_right_id';
        $slotId  = $member[$slotKey] ?? null;

        if (empty($slotId)) {
            return response()->json([
                'success' => false,
                'message' => 'That side is not available for placement.',
            ], 422);
        }

        try {
            $response = $this->ignite->setPlacement(
                baId: $request->ba_id,
                placementParent: (int) $slotId,
                side: $side,
            );
        } catch (\Throwable $e) {
            Log::error('Ignite setPlacement threw', [
                'ba_id' => $request->ba_id,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Ignite unreachable'], 503);
        }

        $code = $response['code'] ?? null;

        if ($code === ResultCode::PLACEMENT_DEADLINE_PASSED->value) {
            return response()->json([
                'success' => false,
                'message' => 'Placement deadline has passed. Ignite has auto-placed this member. Contact operations to move them.',
                'code'    => ResultCode::PLACEMENT_DEADLINE_PASSED->value,
            ], 422);
        }

        if ($code === ResultCode::PLACEMENT_REFUSED->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'That position is not available.',
                'code'    => ResultCode::PLACEMENT_REFUSED->value,
            ], 422);
        }

        if ($code !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Placement failed',
                'code'    => $code,
            ], 422);
        }

        Cache::forget("ignite_member_{$mainBaId}");
        Cache::forget("ignite_member_{$request->ba_id}");
        Cache::forget("ignite_binary_tree_{$mainBaId}");

        $placedUser = User::where('distributor_id', $request->ba_id)->first();
        if ($placedUser) {
            \App\Models\Order::where('user_id', $placedUser->id)
                ->where('ignite_sync_status', 'pending_placement')
                ->get()
                ->each(function ($order) {
                    \App\Jobs\PostOrderToIgniteJob::dispatch($order->id);
                });
        }

        return response()->json([
            'success' => true,
            'message' => 'Placement successful.',
            'data'    => $response['data'] ?? null,
        ]);
    }

    /**
     * Seat one extra TC from a main account's TC Bank at a specific position in the binary tree.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    // public function placeBankedTc(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'ba_id'               => 'required|string',
    //         'side'                => 'required|in:1,2',
    //         'placement_ba_id'     => 'nullable|string',
    //         'placement_member_id' => 'nullable|integer',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json([
    //             'success' => false,
    //             'errors'  => $validator->errors(),
    //         ], 422);
    //     }

    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    //     $side     = (int) $request->side;

    //     $requestedBaId = $request->ba_id;
    //     $baseId = preg_replace('/-(001|002|003)$/', '', $mainBaId);
    //     $allowedBaIds = [$baseId . '-001', $baseId . '-002', $baseId . '-003'];

    //     if (!in_array($requestedBaId, $allowedBaIds)) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You can only place TCs from your own account.',
    //         ], 403);
    //     }

    //     $placementParent = null;

    //     if ($request->filled('placement_ba_id')) {
    //         $placementParent = $request->placement_ba_id;
    //     }
    //     elseif ($request->filled('placement_member_id')) {
    //         $placementParent = (int) $request->placement_member_id;
    //     }
    //     else {
    //         $member  = $this->fetchMemberDetails($mainBaId);
    //         $slotKey = $side === 1 ? 'far_left_id' : 'far_right_id';
    //         $slotId  = $member[$slotKey] ?? null;

    //         if (empty($slotId)) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'That side is not available for placement.',
    //             ], 422);
    //         }
    //         $placementParent = (int) $slotId;
    //     }

    //     try {
    //         $response = $this->ignite->placeBankedTc(
    //             baId:            $requestedBaId,
    //             placementParent: $placementParent,
    //             side:            $side,
    //         );
    //     } catch (\Throwable $e) {
    //         Log::error('Ignite placeBankedTc threw', [
    //             'ba_id' => $requestedBaId,
    //             'error' => $e->getMessage(),
    //         ]);
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Ignite unreachable. Please try again later.',
    //         ], 503);
    //     }

    //     $code = $response['code'] ?? null;

    //     if ($code === ResultCode::TC_BANK_EMPTY->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'TC Bank is empty. You have no extra TCs to place.',
    //             'code'    => ResultCode::TC_BANK_EMPTY->value,
    //         ], 422);
    //     }

    //     if ($code === ResultCode::PLACEMENT_DEADLINE_PASSED->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Placement deadline has passed. Please contact Ignite operations.',
    //             'code'    => ResultCode::PLACEMENT_DEADLINE_PASSED->value,
    //         ], 422);
    //     }

    //     if ($code === ResultCode::PLACEMENT_REFUSED->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $response['msg'] ?? 'That position is not available. It might be taken or held.',
    //             'code'    => ResultCode::PLACEMENT_REFUSED->value,
    //         ], 422);
    //     }

    //     if ($code === ResultCode::NETWORK_BUSY->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Network is busy. Another placement is in progress. Please try again.',
    //             'code'    => ResultCode::NETWORK_BUSY->value,
    //         ], 503);
    //     }

    //     if ($code !== ResultCode::OK->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $response['msg'] ?? 'Failed to place banked TC.',
    //             'code'    => $code,
    //         ], 422);
    //     }

    //     Cache::forget("ignite_member_{$mainBaId}");
    //     Cache::forget("ignite_member_{$requestedBaId}");
    //     Cache::forget("ignite_binary_tree_{$mainBaId}");

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'TC placed successfully at the selected position.',
    //         'data'    => $response['data'] ?? null,
    //     ]);
    // }

    public function placeBankedTc(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'side'                => 'required|in:1,2',
            'placement_ba_id'     => 'nullable|string|regex:/^[A-Z0-9]+-\d{3,}$/',
            'placement_member_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $validator->errors(),
            ], 422);
        }

        // Exactly one of placement_ba_id / placement_member_id, or neither (auto far-end)
        if ($request->filled('placement_ba_id') && $request->filled('placement_member_id')) {
            return response()->json([
                'success' => false,
                'message' => 'Send placement_ba_id or placement_member_id, not both.',
            ], 422);
        }

        $user = Auth::user();

        if (!$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        // Ignite placeBankedTc always acts on the MAIN account (-001)
        $mainBaId = $this->normalizeMainBaId($user->distributor_id);
        $baseId   = preg_replace('/-(001|002|003)$/', '', $mainBaId);
        $side     = (int) $request->side;

        // Resolve the placement parent
        $placementParent = null;

        if ($request->filled('placement_ba_id')) {
            $placementBaId = $request->placement_ba_id;

            // Parent must sit inside the user's own network (own base, any TC -002..-999)
            if (!str_starts_with($placementBaId, $baseId . '-')) {
                return response()->json([
                    'success' => false,
                    'message' => 'You can only place TCs inside your own network.',
                ], 403);
            }

            $placementParent = $placementBaId; // string -> placement_ba_id
        } elseif ($request->filled('placement_member_id')) {
            $placementParent = (int) $request->placement_member_id; // int -> placement_member_id
        } else {
            // No parent chosen: auto far-end of the user's main account on the chosen side
            $member  = $this->fetchMemberDetails($mainBaId);
            $slotKey = $side === 1 ? 'far_left_id' : 'far_right_id';
            $slotId  = $member[$slotKey] ?? null;

            if (empty($slotId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'That side is not available for placement.',
                ], 422);
            }
            $placementParent = (int) $slotId;
        }

        try {
            $response = $this->ignite->placeBankedTc(
                baId: $mainBaId,        // always AIAxxxxxxx-001
                placementParent: $placementParent, // BA ID (string) or member_id (int)
                side: $side,
            );
        } catch (\Throwable $e) {
            Log::error('Ignite placeBankedTc threw', [
                'ba_id'           => $mainBaId,
                'placement'       => $placementParent,
                'side'            => $side,
                'error'           => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Ignite unreachable. Please try again later.',
            ], 503);
        }

        $code = $response['code'] ?? null;

        if ($code === ResultCode::TC_BANK_EMPTY->value) {
            return response()->json([
                'success' => false,
                'message' => 'TC Bank is empty. You have no extra TCs to place.',
                'code'    => ResultCode::TC_BANK_EMPTY->value,
            ], 422);
        }

        if ($code === ResultCode::PLACEMENT_DEADLINE_PASSED->value) {
            return response()->json([
                'success' => false,
                'message' => 'Placement deadline has passed. Please contact Ignite operations.',
                'code'    => ResultCode::PLACEMENT_DEADLINE_PASSED->value,
            ], 422);
        }

        if ($code === ResultCode::PLACEMENT_REFUSED->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'That position is not available. It might be taken or held.',
                'code'    => ResultCode::PLACEMENT_REFUSED->value,
            ], 422);
        }

        if ($code === ResultCode::EXTRA_TC_PARENT_INVALID->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'That parent is not in your binary network.',
                'code'    => ResultCode::EXTRA_TC_PARENT_INVALID->value,
            ], 422);
        }

        if ($code === ResultCode::NETWORK_BUSY->value) {
            return response()->json([
                'success' => false,
                'message' => 'Network is busy. Another placement is in progress. Please try again.',
                'code'    => ResultCode::NETWORK_BUSY->value,
            ], 503);
        }

        if ($code === ResultCode::MEMBER_NOT_FOUND->value) {
            return response()->json([
                'success' => false,
                'message' => 'Placement parent not found.',
                'code'    => ResultCode::MEMBER_NOT_FOUND->value,
            ], 422);
        }

        if ($code === ResultCode::VALIDATION_FAILED->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Invalid placement request.',
                'errors'  => $response['data'] ?? null,
                'code'    => ResultCode::VALIDATION_FAILED->value,
            ], 422);
        }

        if ($code !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Failed to place banked TC.',
                'code'    => $code,
            ], 422);
        }

        // Clear both the main account and parent caches so dashboard refreshes
        Cache::forget("ignite_member_{$mainBaId}");
        Cache::forget("ignite_binary_tree_{$mainBaId}");
        if (is_string($placementParent)) {
            Cache::forget("ignite_member_{$placementParent}");
        }

        // Build a friendly confirmation using Ignite's reply
        $placed = $response['data'] ?? [];
        $placedBaId   = $placed['ba_id'] ?? null;                 // AIA1675197-005
        $parentBaId   = $placed['binary_parent_ba_id'] ?? null;   // AIA1675197-004
        $sideLabel    = ((int) ($placed['binary_side'] ?? $side)) === 1 ? 'Left' : 'Right';

        return response()->json([
            'success' => true,
            'message' => $placedBaId
                ? "TC placed successfully: {$placedBaId} under {$parentBaId} ({$sideLabel})."
                : 'TC placed successfully at the selected position.',
            'data' => [
                'placed_tc' => $placedBaId,
                'parent_tc' => $parentBaId,
                'side'      => (int) ($placed['binary_side'] ?? $side),
                'raw'       => $placed,
            ],
        ]);
    }

    /**
     * Pairing commission results for one settled sales week.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function pairings(Request $request)
    {
        $user = Auth::user();

        if (!$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'year'    => 'required|integer|min:2020|max:2100',
            'week_no' => 'required|integer|min:1|max:53',
            'ba_id'   => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $year   = (int) $request->year;
        $weekNo = (int) $request->week_no;
        $baId   = $request->filled('ba_id') ? trim($request->ba_id) : null;

        try {
            $response = $this->ignite->pairings($year, $weekNo, $baId);
        } catch (\Throwable $e) {
            Log::error('Ignite pairings threw', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Ignite unreachable',
            ], 503);
        }

        if (($response['code'] ?? null) !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Failed to fetch pairings',
                'code'    => $response['code'] ?? null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data'    => $response['data']['rows'] ?? [],
            'total'   => count($response['data']['rows'] ?? []),
            'week'    => ['year' => $year, 'week_no' => $weekNo],
        ]);
    }

    /**
     * Get all of the user's accounts (Base and Extra TCs).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    // public function myAccounts(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId   = $this->normalizeMainBaId($user->distributor_id);
    //     $baseId     = preg_replace('/-(001|002|003)$/', '', $mainBaId);
    //     $member     = $this->fetchMemberDetails($mainBaId);
    //     $myMemberId = $member['member_id'] ?? null;

    //     $planRanks = Cache::remember('ignite_plan_ranks_full', 3600, function () {
    //         try {
    //             $resp = $this->ignite->planRanks();
    //             return ($resp['code'] ?? null) === ResultCode::OK->value
    //                 ? ($resp['data']['ranks'] ?? [])
    //                 : [];
    //         } catch (\Throwable $e) {
    //             return [];
    //         }
    //     });
    //     $rankMap = collect($planRanks)->pluck('name', 'rank_no')->toArray();

    //     $accounts = [];

    //     foreach (['-001', '-002', '-003'] as $suffix) {
    //         $baId = $baseId . $suffix;
    //         $acc  = $this->fetchMemberDetails($baId);

    //         $rankNo = (int) ($acc['rank_no'] ?? 0);
    //         $status = strtolower($acc['membership_status'] ?? 'inactive');

    //         $accounts[] = [
    //             'account_id' => $baId,
    //             'member_id'  => $acc['member_id'] ?? null,
    //             'rank'       => $rankMap[$rankNo] ?? 'Unranked',
    //             'status'     => ($status === 'active') ? 'Activated' : ucfirst($status),
    //             'type'       => 'base',
    //         ];
    //     }

    //     if ($myMemberId) {
    //         $treeResp = $this->ignite->binaryTree($mainBaId, 5);
    //         $rows     = $treeResp['data']['rows'] ?? [];

    //         foreach ($rows as $row) {
    //             if (($row['level'] ?? 0) === 0) {
    //                 continue;
    //             }

    //             if (($row['unilevel_parent_id'] ?? null) !== $myMemberId) {
    //                 continue;
    //             }

    //             $baId = $row['ba_id'] ?? null;
    //             if (!$baId) {
    //                 continue;
    //             }

    //             if (!str_starts_with($baId, $baseId . '-')) {
    //                 continue;
    //             }

    //             if (collect($accounts)->where('account_id', $baId)->isNotEmpty()) {
    //                 continue;
    //             }

    //             $acc    = $this->fetchMemberDetails($baId);
    //             $rankNo = (int) ($acc['rank_no'] ?? 0);
    //             $status = strtolower($acc['membership_status'] ?? 'inactive');

    //             $accounts[] = [
    //                 'account_id' => $baId,
    //                 'member_id'  => $row['member_id'] ?? null,
    //                 'rank'       => $rankMap[$rankNo] ?? 'Unranked',
    //                 'status'     => ($status === 'active') ? 'Activated' : ucfirst($status),
    //                 'type'       => 'extra_tc',
    //             ];
    //         }

    //         foreach (['-004', '-005', '-006'] as $suffix) {
    //             $baId = $baseId . $suffix;

    //             if (collect($accounts)->where('account_id', $baId)->isNotEmpty()) {
    //                 continue;
    //             }

    //             $acc = $this->fetchMemberDetails($baId);

    //             if (!empty($acc) && isset($acc['member_id'])) {
    //                 $rankNo = (int) ($acc['rank_no'] ?? 0);
    //                 $status = strtolower($acc['membership_status'] ?? 'inactive');

    //                 $accounts[] = [
    //                     'account_id' => $baId,
    //                     'member_id'  => $acc['member_id'],
    //                     'rank'       => $rankMap[$rankNo] ?? 'Unranked',
    //                     'status'     => ($status === 'active') ? 'Activated' : ucfirst($status),
    //                     'type'       => 'extra_tc',
    //                 ];
    //             }
    //         }
    //     }

    //     usort($accounts, fn($a, $b) => strcmp($a['account_id'], $b['account_id']));

    //     return response()->json([
    //         'success' => true,
    //         'data'    => $accounts,
    //         'total'   => count($accounts),
    //     ]);
    // }

    public function myAccounts(Request $request)
    {
        $user = Auth::user();

        if (!$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        $mainBaId = $this->normalizeMainBaId($user->distributor_id);
        $baseId   = preg_replace('/-(001|002|003)$/', '', $mainBaId);
        $member   = $this->fetchMemberDetails($mainBaId);
        $myMemberId = $member['member_id'] ?? null;

        $planRanks = Cache::remember('ignite_plan_ranks_full', 3600, function () {
            try {
                $resp = $this->ignite->planRanks();
                return ($resp['code'] ?? null) === ResultCode::OK->value
                    ? ($resp['data']['ranks'] ?? [])
                    : [];
            } catch (\Throwable $e) {
                return [];
            }
        });
        $rankMap = collect($planRanks)->pluck('name', 'rank_no')->toArray();

        $seen  = [];
        $build = function (string $baId, ?int $memberId, string $type) use ($baseId, $rankMap): array {
            $acc    = $this->fetchMemberDetails($baId);
            $rankNo = (int) ($acc['rank_no'] ?? 0);
            $status = strtolower($acc['membership_status'] ?? 'inactive');
            $seq    = (int) substr($baId, strlen($baseId) + 1);

            return [
                'account_id' => $baId,
                'label'      => sprintf('TC-%03d', $seq),
                'sequence'   => $seq,
                'member_id'  => $memberId ?? ($acc['member_id'] ?? null),
                'rank'       => $rankMap[$rankNo] ?? 'Unranked',
                'status'     => ($status === 'active') ? 'Activated' : ucfirst($status),
                'type'       => $type,   //  "base" ya "extra_tc"
            ];
        };

        // 1) Base TCs
        $accounts = [];
        foreach (['-001', '-002', '-003'] as $suffix) {
            $baId = $baseId . $suffix;
            $accounts[] = $build($baId, null, 'base');
            $seen[$baId] = true;
        }

        // 2) Extra TCs from binary tree
        if ($myMemberId) {
            $treeResp = $this->ignite->binaryTree($mainBaId, 5);
            $rows     = $treeResp['data']['rows'] ?? [];

            foreach ($rows as $row) {
                if (($row['level'] ?? 0) === 0) continue;
                if (($row['unilevel_parent_id'] ?? null) !== $myMemberId) continue;

                $baId = $row['ba_id'] ?? null;
                if (!$baId || !str_starts_with($baId, $baseId . '-')) continue;
                if (isset($seen[$baId])) continue;

                $accounts[] = $build($baId, $row['member_id'] ?? null, 'extra_tc');
                $seen[$baId] = true;
            }

            // Fallback -004 to -010
            for ($i = 4; $i <= 10; $i++) {
                $baId = sprintf('%s-%03d', $baseId, $i);
                if (isset($seen[$baId])) continue;

                $acc = $this->fetchMemberDetails($baId);
                if (empty($acc) || !isset($acc['member_id'])) continue;

                $accounts[] = $build($baId, null, 'extra_tc');
                $seen[$baId] = true;
            }
        }

        // Sequence se sort
        usort($accounts, fn($a, $b) => $a['sequence'] <=> $b['sequence']);

        return response()->json([
            'success'    => true,
            'account_id' => $baseId,
            'total'      => count($accounts),
            'accounts'   => $accounts,   //  sirf flat list
        ]);
    }

    /**
     * Get complete TC Bank dashboard data for the UI.
     * Includes balances, qualification status, accounts, available placements, and transactions.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */

    // public function tcBankDashboard(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    //     $baseId   = preg_replace('/-(001|002|003)$/', '', $mainBaId);

    //     // 1. Member details
    //     $member          = $this->fetchMemberDetails($mainBaId);
    //     $tcBankAvailable = (int) ($member['tc_bank_available'] ?? 0);

    //     // 2. Plan ranks -> zone TC CV price
    //     $planResp = Cache::remember('ignite_plan_ranks', 3600, function () {
    //         try {
    //             $resp = $this->ignite->planRanks();
    //             return ($resp['code'] ?? null) === ResultCode::OK->value ? ($resp['data']['plan'] ?? []) : [];
    //         } catch (\Throwable $e) {
    //             return [];
    //         }
    //     });
    //     $zoneTcCvPrice = (float) ($planResp['base_product_cv'] ?? 600);

    //     // 3. Base account + its TCs (-001, -002, -003)
    //     $accounts = [];

    //     $baseAccount = $this->fetchMemberDetails($baseId . '-001');
    //     $baseTcs     = [];

    //     foreach (['-001', '-002', '-003'] as $suffix) {
    //         $tcBaId = $baseId . $suffix;
    //         $tcAcc  = $this->fetchMemberDetails($tcBaId);

    //         $baseTcs[] = [
    //             'tc_label'  => 'TC-' . ltrim($suffix, '-'),
    //             'ba_id'     => $tcBaId,
    //             'member_id' => $tcAcc['member_id'] ?? null,
    //             'rank_no'   => $tcAcc['rank_no'] ?? 0,
    //             'status'    => ucfirst($tcAcc['membership_status'] ?? 'Inactive'),
    //             'qualified' => !empty($tcAcc['qualified_at']),
    //         ];
    //     }

    //     $accounts[] = [
    //         'account_id' => $baseId,
    //         'rank_no'    => $baseAccount['rank_no'] ?? 0,
    //         'status'     => ucfirst($baseAccount['membership_status'] ?? 'Inactive'),
    //         'qualified'  => !empty($baseAccount['qualified_at']),
    //         'type'       => 'base',
    //         'tc_count'   => count($baseTcs),
    //         'tcs'        => $baseTcs,
    //     ];

    //     // 4. Available placements -> grouped by base ID
    //     $groups = [];
    //     try {
    //         $treeResp = $this->ignite->binaryTree($mainBaId, 5);
    //         $treeRows = $treeResp['data']['rows'] ?? [];

    //         foreach ($treeRows as $row) {
    //             $nodeBaId = $row['ba_id'] ?? null;
    //             if (empty($nodeBaId) || str_ends_with($nodeBaId, '-001')) {
    //                 continue;
    //             }

    //             $isLeftFree  = empty($row['far_left_id'])  && empty($row['far_left_ba_id']);
    //             $isRightFree = empty($row['far_right_id']) && empty($row['far_right_ba_id']);

    //             if (!$isLeftFree && !$isRightFree) {
    //                 continue;
    //             }

    //             // AIA1675197-004 -> base AIA1675197, suffix 004
    //             if (preg_match('/^(.*)-(\d{3,})$/', $nodeBaId, $m)) {
    //                 $base        = $m[1];
    //                 $suffix      = $m[2];
    //                 $tcLabel     = 'TC-' . $suffix;   // TC-004
    //             } else {
    //                 $base    = $nodeBaId;
    //                 $suffix  = null;
    //                 $tcLabel = $nodeBaId;
    //             }

    //             $groups[$base] ??= [
    //                 'base_id' => $base,
    //                 'label'   => $base,
    //                 'slots'   => [],
    //             ];

    //             $groups[$base]['slots'][] = [
    //                 'ba_id'           => $nodeBaId,
    //                 'member_id'       => $row['member_id'] ?? null,
    //                 'tc_suffix'       => $suffix,
    //                 'tc_label'        => $tcLabel,        // TC-004
    //                 'display_label'   => $tcLabel,        // dropdown me yahi dikhega
    //                 'left_available'  => $isLeftFree,
    //                 'right_available' => $isRightFree,
    //             ];
    //         }

    //         // sort slots inside each group by suffix numerically
    //         foreach ($groups as &$g) {
    //             usort($g['slots'], fn ($a, $b) => ((int) $a['tc_suffix']) <=> ((int) $b['tc_suffix']));
    //             $g['tc_count'] = count($g['slots']);
    //         }
    //         unset($g);

    //         // sort groups by base id
    //         ksort($groups);
    //         $groups = array_values($groups);

    //     } catch (\Throwable $e) {
    //         $groups = [];
    //     }

    //     // 5. TC bank transactions (unchanged)
    //     $transactions = [];
    //     try {
    //         $txResp = $this->ignite->pointTxs($mainBaId, 0, 100);
    //         $txRows = $txResp['data']['rows'] ?? [];

    //         foreach ($txRows as $tx) {
    //             if (($tx['point_type'] ?? '') === 'tc_bank') {
    //                 $transactions[] = [
    //                     'date'           => \Carbon\Carbon::parse($tx['created_at'])->format('d/m/Y'),
    //                     'category'       => ucfirst($tx['tx_type'] ?? 'Other'),
    //                     'description'    => $tx['description'] ?? '-',
    //                     'tc_bank_change' => (int) $tx['amount'],
    //                     'order_id'       => $tx['order_no'] ?? '-',
    //                     'related_member' => $tx['rel_ba_id'] ?? '-',
    //                 ];
    //             }
    //         }
    //     } catch (\Throwable $e) {
    //         // ignore
    //     }

    //     $qualifiedCount  = collect($accounts[0]['tcs'] ?? [])->where('qualified', true)->count();
    //     $qualifiedStatus = "{$qualifiedCount} / 3";

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'balances' => [
    //                 'available_balance' => $tcBankAvailable,
    //                 'qualified_status'  => $qualifiedStatus,
    //                 'zone_tc_cv_price'  => $zoneTcCvPrice,
    //             ],
    //             'my_accounts'           => $accounts,
    //             'available_slot_groups' => $groups,
    //             'tc_transactions'       => $transactions,
    //         ],
    //     ]);
    // }

    // public function tcBankDashboard(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    //     $baseId   = preg_replace('/-(001|002|003)$/', '', $mainBaId);

    //     // 1. Member details
    //     $member          = $this->fetchMemberDetails($mainBaId);
    //     $tcBankAvailable = (int) ($member['tc_bank_available'] ?? 0);

    //     // 2. Plan ranks -> zone TC CV price
    //     $planResp = Cache::remember('ignite_plan_ranks', 3600, function () {
    //         try {
    //             $resp = $this->ignite->planRanks();
    //             return ($resp['code'] ?? null) === ResultCode::OK->value ? ($resp['data']['plan'] ?? []) : [];
    //         } catch (\Throwable $e) {
    //             return [];
    //         }
    //     });
    //     $zoneTcCvPrice = (float) ($planResp['base_product_cv'] ?? 600);

    //     // 3. Base account + its TCs (-001, -002, -003)
    //     $accounts = [];

    //     $baseNameMap = $this->resolveBaseOwnerNames([$baseId], $mainBaId);
    //     $baseFullName = $baseNameMap[$baseId] ?? 'Unknown Member';

    //     $baseAccount = $this->fetchMemberDetails($baseId . '-001');
    //     $baseTcs     = [];

    //     foreach (['-001', '-002', '-003'] as $suffix) {
    //         $tcBaId = $baseId . $suffix;
    //         $tcAcc  = $this->fetchMemberDetails($tcBaId);

    //         $baseTcs[] = [
    //             'tc_label'  => 'TC-' . ltrim($suffix, '-'),
    //             'ba_id'     => $tcBaId,
    //             'member_id' => $tcAcc['member_id'] ?? null,
    //             'rank_no'   => $tcAcc['rank_no'] ?? 0,
    //             'status'    => ucfirst($tcAcc['membership_status'] ?? 'Inactive'),
    //             'qualified' => !empty($tcAcc['qualified_at']),
    //             'full_name' => $baseFullName,
    //         ];
    //     }

    //     $accounts[] = [
    //         'account_id'    => $baseId,
    //         'full_name'     => $baseFullName,
    //         'display_label' => $baseFullName
    //             ? "{$baseId} — {$baseFullName}"
    //             : $baseId,
    //         'rank_no'   => $baseAccount['rank_no'] ?? 0,
    //         'status'    => ucfirst($baseAccount['membership_status'] ?? 'Inactive'),
    //         'qualified' => !empty($baseAccount['qualified_at']),
    //         'type'      => 'base',
    //         'tc_count'  => count($baseTcs),
    //         'tcs'       => $baseTcs,
    //     ];

    //     // 4. Available placements -> grouped by base ID
    //     $groups = [];
    //     try {
    //         $treeResp = $this->ignite->binaryTree($mainBaId, 5);
    //         $treeRows = $treeResp['data']['rows'] ?? [];

    //         foreach ($treeRows as $row) {
    //             $nodeBaId = $row['ba_id'] ?? null;
    //             if (empty($nodeBaId) || str_ends_with($nodeBaId, '-001')) {
    //                 continue;
    //             }

    //             $isLeftFree  = empty($row['far_left_id'])  && empty($row['far_left_ba_id']);
    //             $isRightFree = empty($row['far_right_id']) && empty($row['far_right_ba_id']);

    //             if (!$isLeftFree && !$isRightFree) {
    //                 continue;
    //             }

    //             // AIA1675197-004 -> base AIA1675197, suffix 004
    //             if (preg_match('/^(.*)-(\d{3,})$/', $nodeBaId, $m)) {
    //                 $base        = $m[1];
    //                 $suffix      = $m[2];
    //                 $tcLabel     = 'TC-' . $suffix;
    //             } else {
    //                 $base    = $nodeBaId;
    //                 $suffix  = null;
    //                 $tcLabel = $nodeBaId;
    //             }

    //             $groups[$base] ??= [
    //                 'base_id' => $base,
    //                 'label'   => $base,
    //                 'slots'   => [],
    //             ];

    //             $groups[$base]['slots'][] = [
    //                 'ba_id'           => $nodeBaId,
    //                 'member_id'       => $row['member_id'] ?? null,
    //                 'tc_suffix'       => $suffix,
    //                 'tc_label'        => $tcLabel,
    //                 'display_label'   => $tcLabel,     // will be replaced below
    //                 'left_available'  => $isLeftFree,
    //                 'right_available' => $isRightFree,
    //             ];
    //         }

    //         //  NEW: Collect every base ID and resolve owner name for EACH group
    //         $allBaseIds = array_keys($groups);
    //         $baseNameMap = $this->resolveBaseOwnerNames($allBaseIds, $mainBaId);

    //         //  NEW: Enrich each group + its slots with the owner's name
    //         foreach ($groups as $baseKey => &$group) {
    //             $ownerName = $baseNameMap[$baseKey] ?? 'Unknown Member';

    //             $group['full_name']     = $ownerName;
    //             $group['display_label'] = $ownerName
    //                 ? "{$baseKey} — {$ownerName}"
    //                 : $baseKey;
    //             $group['label']         = $ownerName
    //                 ? "{$baseKey} — {$ownerName}"
    //                 : $baseKey;

    //             // Enrich each slot with the same owner name
    //             foreach ($group['slots'] as &$slot) {
    //                 $slot['full_name']     = $ownerName;
    //                 $slot['display_label'] = $ownerName
    //                     ? "{$slot['tc_label']} — {$ownerName}"
    //                     : $slot['tc_label'];
    //             }
    //             unset($slot);
    //         }
    //         unset($group);

    //         // sort slots inside each group by suffix numerically
    //         foreach ($groups as &$g) {
    //             usort($g['slots'], fn($a, $b) => ((int) $a['tc_suffix']) <=> ((int) $b['tc_suffix']));
    //             $g['tc_count'] = count($g['slots']);
    //         }
    //         unset($g);

    //         // sort groups by base id
    //         ksort($groups);
    //         $groups = array_values($groups);
    //     } catch (\Throwable $e) {
    //         $groups = [];
    //     }

    //     // 5. TC bank transactions (unchanged)
    //     $transactions = [];
    //     try {
    //         $txResp = $this->ignite->pointTxs($mainBaId, 0, 100);
    //         $txRows = $txResp['data']['rows'] ?? [];

    //         foreach ($txRows as $tx) {
    //             if (($tx['point_type'] ?? '') === 'tc_bank') {
    //                 $transactions[] = [
    //                     'date'           => \Carbon\Carbon::parse($tx['created_at'])->format('d/m/Y'),
    //                     'category'       => ucfirst($tx['tx_type'] ?? 'Other'),
    //                     'description'    => $tx['description'] ?? '-',
    //                     'tc_bank_change' => (int) $tx['amount'],
    //                     'order_id'       => $tx['order_no'] ?? '-',
    //                     'related_member' => $tx['rel_ba_id'] ?? '-',
    //                 ];
    //             }
    //         }
    //     } catch (\Throwable $e) {
    //         // ignore
    //     }

    //     $qualifiedCount  = collect($accounts[0]['tcs'] ?? [])->where('qualified', true)->count();
    //     $qualifiedStatus = "{$qualifiedCount} / 3";

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'balances' => [
    //                 'available_balance' => $tcBankAvailable,
    //                 'qualified_status'  => $qualifiedStatus,
    //                 'zone_tc_cv_price'  => $zoneTcCvPrice,
    //             ],
    //             'my_accounts'           => $accounts,
    //             'available_slot_groups' => $groups,
    //             'tc_transactions'       => $transactions,
    //         ],
    //     ]);
    // }

      public function tcBankDashboard(Request $request)
{
    $user = Auth::user();

    if (!$user || !$user->distributor_id) {
        return response()->json([
            'success' => false,
            'message' => 'You are not registered on Ignite yet.',
        ], 422);
    }

    $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    $baseId = preg_replace('/-(001|002|003)$/', '', $mainBaId);

    // =====================================================
    // 1. MEMBER DETAILS AND TC BANK BALANCE
    // =====================================================

    $member = $this->fetchMemberDetails($mainBaId) ?? [];

    $tcBankAvailable = (int) (
        $member['tc_bank_available'] ?? 0
    );

    // =====================================================
    // 2. PLAN RANKS AND EXTRA TC CV PRICE
    // =====================================================

    $planResp = Cache::remember(
        'ignite_plan_ranks',
        3600,
        function () {
            try {
                $resp = $this->ignite->planRanks();

                return ($resp['code'] ?? null) === ResultCode::OK->value
                    ? ($resp['data']['plan'] ?? [])
                    : [];

            } catch (\Throwable $e) {
                return [];
            }
        }
    );

    $zoneTcCvPrice = (float) (
        $planResp['base_product_cv'] ?? 600
    );

    // =====================================================
    // 3. FETCH ALL TCs FROM EXISTING myAccounts()
    // =====================================================

    $accounts = [];
    $allTcs = [];

    try {

        $myAccountsResponse = $this->myAccounts($request);
        $myAccountsData = $myAccountsResponse->getData(true);

        if (
            $myAccountsResponse->getStatusCode() !== 200 ||
            empty($myAccountsData['success']) ||
            !isset($myAccountsData['accounts']) ||
            !is_array($myAccountsData['accounts'])
        ) {
            throw new \RuntimeException(
                'Unable to fetch tracking centres from myAccounts.'
            );
        }

        // Include all base and extra TCs
        $allTcs = $myAccountsData['accounts'];

        \Illuminate\Support\Facades\Log::info(
            '[IGNITE][TC_BANK][SOURCE_ACCOUNTS]',
            [
                'user_id' => $user->id,
                'base_id' => $baseId,
                'total'   => count($allTcs),
                'tc_ids'  => array_column($allTcs, 'account_id'),
            ]
        );

    } catch (\Throwable $e) {

        \Illuminate\Support\Facades\Log::error(
            '[IGNITE][TC_BANK][MY_ACCOUNTS_FAILED]',
            [
                'base_id' => $baseId,
                'error'   => $e->getMessage(),
            ]
        );

        return response()->json([
            'success' => false,
            'message' => 'Unable to fetch tracking centres.',
        ], 502);
    }

    // =====================================================
    // 4. RESOLVE BASE ACCOUNT OWNER NAME
    // =====================================================

    $baseNameMap = $this->resolveBaseOwnerNames(
        [$baseId],
        $mainBaId
    );

    $baseFullName = $baseNameMap[$baseId]
        ?? 'Unknown Member';

    $baseTcs = [];
    $baseAccount = $member;

    // =====================================================
    // 5. PREPARE ALL BASE + EXTRA TRACKING CENTRES
    // =====================================================

    foreach ($allTcs as $tc) {

        $tcBaId = $tc['account_id'];

        try {

            // Reuse main account details
            $tcAcc = $tcBaId === $mainBaId
                ? $member
                : $this->fetchMemberDetails($tcBaId);

            if (!is_array($tcAcc)) {
                $tcAcc = [];
            }

        } catch (\Throwable $e) {

            $tcAcc = [];

            \Illuminate\Support\Facades\Log::warning(
                '[IGNITE][TC_BANK][TC_DETAILS_FAILED]',
                [
                    'ba_id' => $tcBaId,
                    'error' => $e->getMessage(),
                ]
            );
        }

        // Membership status from Ignite
        $status = $tcAcc['membership_status']
            ?? $tc['status']
            ?? 'Inactive';

        // Maintain existing dashboard status format
        if (strtolower($status) === 'activated') {
            $status = 'active';
        }

        // Main account details
        if ($tcBaId === $baseId . '-001') {
            $baseAccount = array_replace(
                $member,
                $tcAcc
            );
        }

        // Include every TC returned by myAccounts()
        $baseTcs[] = [
            'tc_label' => $tc['label'],

            'ba_id' => $tcBaId,

            'member_id' => $tc['member_id']
                ?? ($tcAcc['member_id'] ?? null),

            'rank_no' => $tcAcc['rank_no'] ?? 0,

            'status' => ucfirst(strtolower($status)),

            // Qualification based on Ignite qualified_at
            'qualified' => !empty($tcAcc['qualified_at']),

            'full_name' => $baseFullName,
        ];
    }

    // Sort TCs numerically: 001, 002, 003, 004...
    usort($baseTcs, function ($a, $b) {
        return (int) substr($a['tc_label'], 3)
            <=> (int) substr($b['tc_label'], 3);
    });

    // =====================================================
    // 6. PREPARE GROUPED MY ACCOUNTS RESPONSE
    // =====================================================

    $accounts[] = [
        'account_id' => $baseId,

        'full_name' => $baseFullName,

        'display_label' => $baseFullName
            ? "{$baseId} — {$baseFullName}"
            : $baseId,

        'rank_no' => $baseAccount['rank_no'] ?? 0,

        'status' => ucfirst(
            $baseAccount['membership_status'] ?? 'Inactive'
        ),

        'qualified' => !empty(
            $baseAccount['qualified_at']
        ),

        'type' => 'base',

        'tc_count' => count($baseTcs),

        'tcs' => $baseTcs,
    ];

    \Illuminate\Support\Facades\Log::info(
        '[IGNITE][TC_BANK][SHARED_ACCOUNTS]',
        [
            'user_id' => $user->id,
            'base_id' => $baseId,

            'my_accounts_count' => count($allTcs),

            'dashboard_tc_count' => count($baseTcs),

            'source_tc_ids' => array_column(
                $allTcs,
                'account_id'
            ),

            'dashboard_tc_ids' => array_column(
                $baseTcs,
                'ba_id'
            ),
        ]
    );

    // =====================================================
    // 7. AVAILABLE PLACEMENTS - EXISTING LOGIC
    // =====================================================

    $groups = [];

    try {

        $treeResp = $this->ignite->binaryTree(
            $mainBaId,
            5
        );

        $treeRows = $treeResp['data']['rows'] ?? [];

        foreach ($treeRows as $row) {

            $nodeBaId = $row['ba_id'] ?? null;

            if (
                empty($nodeBaId) ||
                str_ends_with($nodeBaId, '-001')
            ) {
                continue;
            }

            $isLeftFree = empty($row['far_left_id'])
                && empty($row['far_left_ba_id']);

            $isRightFree = empty($row['far_right_id'])
                && empty($row['far_right_ba_id']);

            if (!$isLeftFree && !$isRightFree) {
                continue;
            }

            // Example: AIA1675197-004
            if (
                preg_match(
                    '/^(.*)-(\d{3,})$/',
                    $nodeBaId,
                    $m
                )
            ) {

                $base = $m[1];
                $suffix = $m[2];
                $tcLabel = 'TC-' . $suffix;

            } else {

                $base = $nodeBaId;
                $suffix = null;
                $tcLabel = $nodeBaId;
            }

            $groups[$base] ??= [
                'base_id' => $base,
                'label' => $base,
                'slots' => [],
            ];

            $groups[$base]['slots'][] = [
                'ba_id' => $nodeBaId,

                'member_id' => $row['member_id'] ?? null,

                'tc_suffix' => $suffix,

                'tc_label' => $tcLabel,

                'display_label' => $tcLabel,

                'left_available' => $isLeftFree,

                'right_available' => $isRightFree,
            ];
        }

        // Resolve owner names
        $allBaseIds = array_keys($groups);

        $placementNameMap = !empty($allBaseIds)
            ? $this->resolveBaseOwnerNames(
                $allBaseIds,
                $mainBaId
            )
            : [];

        // Enrich groups and slots
        foreach ($groups as $baseKey => &$group) {

            $ownerName = $placementNameMap[$baseKey]
                ?? 'Unknown Member';

            $group['full_name'] = $ownerName;

            $group['display_label'] = $ownerName
                ? "{$baseKey} — {$ownerName}"
                : $baseKey;

            $group['label'] = $ownerName
                ? "{$baseKey} — {$ownerName}"
                : $baseKey;

            foreach ($group['slots'] as &$slot) {

                $slot['full_name'] = $ownerName;

                $slot['display_label'] = $ownerName
                    ? "{$slot['tc_label']} — {$ownerName}"
                    : $slot['tc_label'];
            }

            unset($slot);
        }

        unset($group);

        // Sort tracking centres inside groups
        foreach ($groups as &$g) {

            usort(
                $g['slots'],
                fn($a, $b) =>
                    ((int) $a['tc_suffix'])
                    <=>
                    ((int) $b['tc_suffix'])
            );

            $g['tc_count'] = count($g['slots']);
        }

        unset($g);

        // Sort groups by base ID
        ksort($groups);

        $groups = array_values($groups);

    } catch (\Throwable $e) {

        $groups = [];

        \Illuminate\Support\Facades\Log::warning(
            '[IGNITE][TC_BANK][PLACEMENTS_FAILED]',
            [
                'base_id' => $baseId,
                'error' => $e->getMessage(),
            ]
        );
    }

    // =====================================================
    // 8. TC BANK TRANSACTIONS - EXISTING LOGIC
    // =====================================================

    $transactions = [];

    try {

        $txResp = $this->ignite->pointTxs(
            $mainBaId,
            0,
            100
        );

        $txRows = $txResp['data']['rows'] ?? [];

        foreach ($txRows as $tx) {

            if (
                ($tx['point_type'] ?? '') !== 'tc_bank'
            ) {
                continue;
            }

            $transactions[] = [
                'date' => \Carbon\Carbon::parse(
                    $tx['created_at']
                )->format('d/m/Y'),

                'category' => ucfirst(
                    $tx['tx_type'] ?? 'Other'
                ),

                'description' => $tx['description'] ?? '-',

                'tc_bank_change' => (int) (
                    $tx['amount'] ?? 0
                ),

                'order_id' => $tx['order_no'] ?? '-',

                'related_member' => $tx['rel_ba_id'] ?? '-',
            ];
        }

    } catch (\Throwable $e) {

        \Illuminate\Support\Facades\Log::warning(
            '[IGNITE][TC_BANK][TRANSACTIONS_FAILED]',
            [
                'base_id' => $baseId,
                'error' => $e->getMessage(),
            ]
        );
    }

    // =====================================================
    // 9. QUALIFICATION STATUS - BASE AND EXTRA TCs
    // =====================================================

    $tcCollection = collect($baseTcs);

    // 9.1. Overall qualification (base + extra TCs)
    $totalTcs = $tcCollection->count();

    $qualifiedCount = $tcCollection
        ->whereStrict('qualified', true)
        ->count();

    $qualifiedStatus = "{$qualifiedCount} / {$totalTcs}";

    // 9.2. Base TC qualification (001, 002, 003)
    $baseTcCollection = $tcCollection->whereIn('ba_id', [
        $baseId . '-001',
        $baseId . '-002',
        $baseId . '-003',
    ]);

    $baseQualifiedCount = $baseTcCollection
        ->whereStrict('qualified', true)
        ->count();

    $baseQualifiedStatus = "{$baseQualifiedCount} / 3";

    // 9.3. Qualification log
    \Illuminate\Support\Facades\Log::info(
        '[IGNITE][TC_BANK][QUALIFICATION_STATUS]',
        [
            'base_id' => $baseId,

            'total_tcs' => $totalTcs,

            'qualified_tcs' => $qualifiedCount,

            'base_qualified_tcs' => $baseQualifiedCount,

            'qualified_status' => $qualifiedStatus,

            'base_qualified_status' => $baseQualifiedStatus,

            'tc_bank_available' => $tcBankAvailable,

            'zone_tc_cv_price' => $zoneTcCvPrice,
        ]
    );

    // =====================================================
    // 10. FINAL RESPONSE
    // =====================================================

    return response()->json([
        'success' => true,

        'data' => [
            'balances' => [
                'available_balance' => $tcBankAvailable,

                // Overall TC qualification
                'qualified_status' => $qualifiedStatus,

                // Original base TC qualification
                'base_qualified_status' => $baseQualifiedStatus,

                // Extra TC CV price from Ignite plan
                'zone_tc_cv_price' => $zoneTcCvPrice,
            ],

            'my_accounts' => $accounts,

            'available_slot_groups' => $groups,

            'tc_transactions' => $transactions,
        ],
    ]);
}

    // ==================== PRIVATE HELPERS ====================

    /**
     * Normalize a BA ID to its main account (-001).
     *
     * @param  string  $baId
     * @return string
     */
    private function normalizeMainBaId(string $baId): string
    {
        if (preg_match('/-(002|003)$/', $baId)) {
            return preg_replace('/-(002|003)$/', '-001', $baId);
        }
        return $baId;
    }

    /**
     * Fetch memberDetails() with a short cache. Returns [] on error.
     *
     * @param  string  $baId
     * @return array
     */
    private function fetchMemberDetails(string $baId): array
    {
        return Cache::remember("ignite_member_{$baId}", 60, function () use ($baId) {
            try {
                $resp = $this->ignite->memberDetails($baId);
                if (($resp['code'] ?? null) === ResultCode::OK->value) {
                    return $resp['data'] ?? [];
                }
            } catch (\Throwable $e) {
                Log::warning('memberDetails failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
            }
            return [];
        });
    }

    /**
     * Determine the weaker leg based on left and right volumes.
     *
     * @param  float  $left
     * @param  float  $right
     * @return string  'left', 'right', or 'equal'
     */
    private function getWeakerLeg(float $left, float $right): string
    {
        if ($left == 0 && $right == 0) return 'equal';
        if ($left < $right) return 'left';
        if ($right < $left) return 'right';
        return 'equal';
    }

    /**
     * Get the authenticated distributor's direct referrals (level 1).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    // public function myReferrals(Request $request)
    // {
    //     $user = Auth::user();

    //     if (!$user->distributor_id) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'You are not registered on Ignite yet.',
    //         ], 422);
    //     }

    //     $mainBaId = $this->normalizeMainBaId($user->distributor_id);
    //     $response = $this->ignite->unilevelTree($mainBaId, 3);

    //     if (($response['code'] ?? null) !== ResultCode::OK->value) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $response['msg'] ?? 'Failed to fetch referrals',
    //             'code'    => $response['code'] ?? null,
    //         ], 422);
    //     }

    //     $rows = $response['data']['rows'] ?? [];
    //     $referrals = collect($rows)->where('level', '>', 0)->values();

    //     // Pagination
    //     $perPage = min((int) $request->input('per_page', 20), 50);
    //     $page    = max((int) $request->input('page', 1), 1);
    //     $total   = $referrals->count();
    //     $paginated = $referrals->slice(($page - 1) * $perPage, $perPage)->values();

    //     // Enrich only paginated rows
    //     // Strip -001 / -002 suffix before DB lookup
    //     $baIds = $paginated->pluck('ba_id')->filter()
    //         ->map(fn($id) => preg_replace('/-\d{3}$/', '', $id))
    //         ->unique()->values()->all();

    //     $localUsers = User::whereIn('distributor_id', $baIds)
    //         ->get(['distributor_id', 'full_name', 'email', 'created_at'])
    //         ->keyBy('distributor_id');

    //     $rankNames = $this->getRankNames();

    //     // Referrals count map (from full tree) — also normalize parent ids
    //     $referralsByParent = collect($rows)
    //         ->groupBy(fn($r) => preg_replace('/-\d{3}$/', '', $r['unilevel_parent_ba_id'] ?? ''))
    //         ->map->count();

    //     $data = $paginated->map(function ($row) use ($localUsers, $rankNames, $referralsByParent) {
    //         $rawBaId = $row['ba_id'] ?? null;
    //         // Strip -001 / -002 suffix from ba_id
    //         $baId = $rawBaId ? preg_replace('/-\d{3}$/', '', $rawBaId) : null;
    //         $localUser = $baId ? ($localUsers[$baId] ?? null) : null;

    //         $member = $rawBaId ? $this->fetchMemberDetails($rawBaId) : [];

    //         $rankNo = $member['rank_no'] ?? 0;
    //         $cvLeft = (float) ($member['cv_left'] ?? $row['cv_left'] ?? 0);
    //         $cvRight = (float) ($member['cv_right'] ?? $row['cv_right'] ?? 0);

    //         return [
    //             'member_id'   => $row['member_id'] ?? null,
    //             'ba_id'       => $baId,
    //             'full_name'   => $localUser?->full_name ?? 'Unknown Member',
    //             'email'       => $localUser?->email,
    //             'rank_no'     => $rankNo,
    //             'rank_name'   => $rankNames[$rankNo] ?? '—',
    //             'cv'          => number_format($cvLeft + $cvRight, 2, '.', ''),
    //             'referrals'   => $referralsByParent[$baId] ?? 0,
    //             'status'      => ucfirst($member['membership_status'] ?? '—'),
    //             'joined_at'   => $localUser?->created_at?->toDateTimeString(),
    //             'level'       => $row['level'] ?? null,
    //             'binary_side' => $row['binary_side'] ?? null,
    //         ];
    //     })->values()->all();

    //     return response()->json([
    //         'success'    => true,
    //         'data'       => $data,
    //         'pagination' => [
    //             'total'        => $total,
    //             'per_page'     => $perPage,
    //             'current_page' => $page,
    //             'last_page'    => (int) ceil($total / $perPage),
    //         ],
    //     ]);
    // }
    
    public function myReferrals(Request $request)
    {
        $user = Auth::user();
    
        if (!$user || !$user->distributor_id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }
    
        $mainBaId = $this->normalizeMainBaId(
            $user->distributor_id
        );
    
        $response = $this->ignite->unilevelTree(
            $mainBaId,
            3
        );
    
        if (
            ($response['code'] ?? null) !==
            ResultCode::OK->value
        ) {
            return response()->json([
                'success' => false,
                'message' => $response['msg']
                    ?? 'Failed to fetch referrals',
                'code' => $response['code'] ?? null,
            ], 422);
        }
    
        $rows = $response['data']['rows'] ?? [];
    
        /*
        |--------------------------------------------------------------------------
        | Resolve Root Distributor
        |--------------------------------------------------------------------------
        */
    
        $root = collect($rows)->firstWhere('level', 0);
    
        $rootMemberId = $root['member_id'] ?? null;
    
        if (!$rootMemberId) {
    
            $rootMember = $this->fetchMemberDetails(
                $mainBaId
            );
    
            $rootMemberId = $rootMember['member_id'] ?? null;
        }
    
        if (!$rootMemberId) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to verify distributor.',
            ], 502);
        }
    
        $rootMemberId = (string) $rootMemberId;
    
        /*
        |--------------------------------------------------------------------------
        | 1. Direct Sponsored Members Only
        |--------------------------------------------------------------------------
        */
    
        $referrals = collect($rows)
            ->filter(function ($row) use ($rootMemberId) {
    
                return (int) ($row['level'] ?? 0) === 1 &&
                    (string) ($row['unilevel_parent_id'] ?? '') ===
                    $rootMemberId;
    
            })
            ->values();
    
        $total = $referrals->count();
    
        /*
        |--------------------------------------------------------------------------
        | 2. Resolve All Direct Referral Names
        |--------------------------------------------------------------------------
        */
    
        $baIds = $referrals
            ->pluck('ba_id')
            ->filter()
            ->map(fn ($id) => preg_replace(
                '/-\d{3}$/',
                '',
                $id
            ))
            ->unique()
            ->values()
            ->all();
    
        $localUsers = User::whereIn(
            'distributor_id',
            $baIds
        )
            ->get([
                'distributor_id',
                'full_name',
                'email',
                'created_at',
            ])
            ->keyBy('distributor_id');
    
        $rankNames = $this->getRankNames();
    
        $referralsByParent = collect($rows)
            ->groupBy(fn ($row) => preg_replace(
                '/-\d{3}$/',
                '',
                $row['unilevel_parent_ba_id'] ?? ''
            ))
            ->map->count();
    
        /*
        |--------------------------------------------------------------------------
        | 3. Member Details Request Cache
        |--------------------------------------------------------------------------
        */
    
        $memberCache = [];
    
        $getMember = function ($baId) use (&$memberCache) {
    
            if (!$baId) {
                return [];
            }
    
            $key = strtoupper(trim($baId));
    
            if (!array_key_exists($key, $memberCache)) {
    
                $memberCache[$key] =
                    $this->fetchMemberDetails($key);
            }
    
            return $memberCache[$key];
        };
    
        /*
        |--------------------------------------------------------------------------
        | 4. Existing Tree Nodes Map
        |--------------------------------------------------------------------------
        */
    
        $nodes = collect($rows)
            ->filter(fn ($row) => !empty($row['member_id']))
            ->keyBy('member_id')
            ->all();
    
        $legCache = [];
    
        /*
        |--------------------------------------------------------------------------
        | 5. Resolve Actual Left/Right Leg From Root
        |--------------------------------------------------------------------------
        */
    
        $resolveNetworkSide = function (
            array $member
        ) use (
            $rootMemberId,
            $getMember,
            &$nodes,
            &$legCache
        ) {
    
            $current = $member;
    
            $visited = [];
    
            $resolvedSide = null;
    
            $iterations = 0;
    
            while (
                !empty($current['member_id']) &&
                $iterations < 1000
            ) {
    
                $iterations++;
    
                $currentId = (string) $current['member_id'];
    
                if ($currentId === $rootMemberId) {
                    break;
                }
    
                if (array_key_exists($currentId, $legCache)) {
    
                    $resolvedSide = $legCache[$currentId];
    
                    break;
                }
    
                if (isset($visited[$currentId])) {
                    break;
                }
    
                $visited[$currentId] = true;
    
                $parentId = (string) (
                    $current['binary_parent_id'] ?? ''
                );
    
                $parentBaId = $current[
                    'binary_parent_ba_id'
                ] ?? null;
    
                /*
                 * If the current member is directly below
                 * the logged-in root, its binary side is
                 * the actual network leg.
                 */
    
                if ($parentId === $rootMemberId) {
    
                    $side = (int) (
                        $current['binary_side'] ?? 0
                    );
    
                    $resolvedSide = in_array(
                        $side,
                        [1, 2],
                        true
                    ) ? $side : null;
    
                    break;
                }
    
                if (
                    $parentId === '' ||
                    $parentId === '0'
                ) {
                    break;
                }
    
                /*
                 * Reuse existing parent information.
                 */
    
                $parent = $nodes[$parentId] ?? [];
    
                $hasParentFields = (
                    array_key_exists(
                        'binary_parent_id',
                        $parent
                    ) &&
                    array_key_exists(
                        'binary_parent_ba_id',
                        $parent
                    ) &&
                    array_key_exists(
                        'binary_side',
                        $parent
                    )
                );
    
                if (!$hasParentFields) {
    
                    $parentDetails = $getMember(
                        $parentBaId
                    );
    
                    if (
                        empty($parentDetails) ||
                        (string) (
                            $parentDetails['member_id'] ?? ''
                        ) !== $parentId
                    ) {
                        break;
                    }
    
                    $parent = array_replace(
                        $parent,
                        $parentDetails
                    );
    
                    $nodes[$parentId] = $parent;
                }
    
                if (
                    (string) ($parent['member_id'] ?? '') !==
                    $parentId
                ) {
                    break;
                }
    
                $current = $parent;
            }
    
            /*
             * Cache resolved leg for common ancestor paths.
             */
    
            foreach ($visited as $memberId => $value) {
    
                $legCache[$memberId] = $resolvedSide;
            }
    
            return $resolvedSide;
        };
    
        /*
        |--------------------------------------------------------------------------
        | 6. Summary Variables
        |--------------------------------------------------------------------------
        */
    
        $leftPosition = 0;
        $rightPosition = 0;
        $unresolvedPosition = 0;
        $totalCv = 0;
        $cvUnavailable = 0;
    
        /*
        |--------------------------------------------------------------------------
        | 7. Calculate Complete Direct Referrals
        | Before Pagination
        |--------------------------------------------------------------------------
        */
    
        $allData = $referrals->map(function ($row) use (
            $localUsers,
            $rankNames,
            $referralsByParent,
            $getMember,
            $resolveNetworkSide,
            &$nodes,
            &$leftPosition,
            &$rightPosition,
            &$unresolvedPosition,
            &$totalCv,
            &$cvUnavailable
        ) {
    
            $rawBaId = $row['ba_id'] ?? null;
    
            $baId = $rawBaId
                ? preg_replace('/-\d{3}$/', '', $rawBaId)
                : null;
    
            $localUser = $baId
                ? ($localUsers[$baId] ?? null)
                : null;
    
            $member = $getMember($rawBaId);
    
            /*
             * Ensure memberDetails belongs to this row.
             */
    
            if (
                !empty($member) &&
                (string) ($member['member_id'] ?? '') !==
                (string) ($row['member_id'] ?? '')
            ) {
                $member = [];
            }
    
            $node = array_replace(
                $row,
                $member
            );
    
            if (!empty($node['member_id'])) {
    
                $nodes[$node['member_id']] = $node;
            }
    
            /*
            |--------------------------------------------------------------------------
            | Actual Left/Right Position
            |--------------------------------------------------------------------------
            */
    
            $networkSide = $resolveNetworkSide(
                $node
            );
    
            if ($networkSide === 1) {
    
                $leftPosition++;
    
            } elseif ($networkSide === 2) {
    
                $rightPosition++;
    
            } else {
    
                $unresolvedPosition++;
            }
    
            /*
            |--------------------------------------------------------------------------
            | CV Calculation
            |--------------------------------------------------------------------------
            */
    
            $rawCvLeft = $member['cv_left']
                ?? $row['cv_left']
                ?? null;
    
            $rawCvRight = $member['cv_right']
                ?? $row['cv_right']
                ?? null;
    
            if (
                !is_numeric($rawCvLeft) ||
                !is_numeric($rawCvRight)
            ) {
                $cvUnavailable++;
            }
    
            $cvLeft = (float) ($rawCvLeft ?? 0);
    
            $cvRight = (float) ($rawCvRight ?? 0);
    
            $memberCv = $cvLeft + $cvRight;
    
            $totalCv += $memberCv;
    
            $rankNo = $member['rank_no'] ?? 0;
    
            /*
            |--------------------------------------------------------------------------
            | Individual Referral Response
            |--------------------------------------------------------------------------
            */
    
            return [
                'member_id' => $row['member_id'] ?? null,
    
                'ba_id' => $baId,
    
                'full_name' => $localUser?->full_name
                    ?? 'Unknown Member',
    
                'email' => $localUser?->email,
    
                'rank_no' => $rankNo,
    
                'rank_name' => $rankNames[$rankNo] ?? '—',
    
                'cv' => number_format(
                    $memberCv,
                    2,
                    '.',
                    ''
                ),
    
                'referrals' => $referralsByParent[$baId] ?? 0,
    
                'status' => ucfirst(
                    $member['membership_status'] ?? '—'
                ),
    
                'joined_at' => $localUser?->created_at
                    ?->toDateTimeString(),
    
                'level' => $row['level'] ?? null,
    
                // Original immediate parent position.
                'binary_side' => $row['binary_side'] ?? null,
    
                // Actual position from logged-in root.
                'network_side' => $networkSide,
    
                'network_position' => match ($networkSide) {
                    1 => 'Left',
                    2 => 'Right',
                    default => 'Unresolved',
                },
            ];
    
        })->values();
    
        /*
        |--------------------------------------------------------------------------
        | 8. Apply Pagination After Summary Calculation
        |--------------------------------------------------------------------------
        */
    
        $perPage = min(
            max((int) $request->input('per_page', 20), 1),
            50
        );
    
        $page = max(
            (int) $request->input('page', 1),
            1
        );
    
        $data = $allData
            ->slice(
                ($page - 1) * $perPage,
                $perPage
            )
            ->values()
            ->all();
    
        /*
        |--------------------------------------------------------------------------
        | 9. Final Response
        |--------------------------------------------------------------------------
        */
    
        return response()->json([
            'success' => true,
    
            'data' => $data,
    
            'summary' => [
                'direct_referrals' => $total,
    
                'left_position' => $leftPosition,
    
                'right_position' => $rightPosition,
    
                'unresolved_position' => $unresolvedPosition,
    
                'total_cv' => number_format(
                    $totalCv,
                    2,
                    '.',
                    ''
                ),
    
                'cv_complete' => $cvUnavailable === 0,
    
                'cv_unavailable_count' => $cvUnavailable,
            ],
    
            'pagination' => [
                'total' => $total,
    
                'per_page' => $perPage,
    
                'current_page' => $page,
    
                'last_page' => (int) ceil(
                    $total / $perPage
                ),
            ],
        ]);
    }

    /**
     * Fetch rank names from planRanks (cached 1 hour).
     * Returns array: [rank_no => name].
     *
     * @return array
     */
    private function getRankNames(): array
    {
        return Cache::remember('ignite_rank_names', 3600, function () {
            try {
                $resp = $this->ignite->planRanks();
                if (($resp['code'] ?? null) !== ResultCode::OK->value) {
                    return [];
                }
                $ranks = $resp['data']['ranks'] ?? [];
                return collect($ranks)->pluck('name', 'rank_no')->all();
            } catch (\Throwable $e) {
                Log::warning('planRanks failed', ['error' => $e->getMessage()]);
                return [];
            }
        });
    }

    /**
     * Read the selected tracking centre's current balances, pending CV by
     * original sales week, and the separate settlement/pairing result.
     */
    public function cvCounter(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }
        if (empty($user->distributor_id)) {
            return response()->json(['success' => false, 'message' => 'Not registered on Ignite'], 422);
        }

        $validator = Validator::make($request->all(), [
            'ba_id'   => 'required|string|max:50',
            'year'    => 'required|integer|min:2020|max:2100',
            'week_no' => 'required|integer|min:1|max:53',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $baId = trim($request->ba_id);
        $year = (int) $request->year;
        $weekNo = (int) $request->week_no;
        $ownBaId = trim((string) $user->distributor_id);
        $ownBase = preg_replace('/(?:-\d{3,})+$/', '', $ownBaId);
        // Reject unrelated BA IDs before fetching any of their data.
        if (!preg_match('/^' . preg_quote($ownBase, '/') . '(?:-\d{3,})*$/D', $baId)) {
            return response()->json(['success' => false, 'message' => 'This tracking centre does not belong to your account.'], 403);
        }

        // Verify actual node ownership using Ignite member IDs, not just a BA prefix.
        try {
            $ownResponse = $this->ignite->memberDetails($ownBaId);
            $ownMember = $ownResponse['data'] ?? [];
            if (($ownResponse['code'] ?? null) !== ResultCode::OK->value || empty($ownMember['member_id'])) {
                throw new \RuntimeException('Unable to verify the authenticated Ignite account.');
            }
            $memberResponse = $baId === $ownBaId ? $ownResponse : $this->ignite->memberDetails($baId);
            if (($memberResponse['code'] ?? null) === ResultCode::MEMBER_NOT_FOUND->value) {
                return response()->json(['success' => false, 'message' => 'Tracking centre not found.'], 404);
            }
            $member = $memberResponse['data'] ?? [];
            if (($memberResponse['code'] ?? null) !== ResultCode::OK->value || empty($member['member_id'])) {
                throw new \RuntimeException('Unable to read selected Ignite member.');
            }
            $ownMainId = (string) (($ownMember['main_member_id'] ?? null) ?:  $ownMember['member_id']);
            $selectedMainId = (string) (($member['main_member_id'] ?? null) ?:  $member['member_id']);
            if ($ownMainId !== $selectedMainId) {
                return response()->json(['success' => false, 'message' => 'This tracking centre does not belong to your account.'], 403);
            }
        } catch (\Throwable $e) {
            Log::warning('CV counter member verification failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Unable to verify tracking centre with Ignite.'], 503);
        }

        $period = $this->getCvCounterSalesWeek($year, $weekNo);
        if ($period['status'] === 'invalid_week') {
            return response()->json(['success' => false, 'message' => 'The selected sales week does not exist in the Ignite calendar.'], 422);
        }
        $weeklyCv = $this->getCvCounterWeeklyCv($baId, $year, $weekNo, $period['status']);

        // Pairing rows are settlement results, not original sales-week CV credits.
        $pairingRow = null;
        $pairingStatus = $period['status'] === 'future' ? 'future_week' : 'api_unavailable';
        if ($period['status'] !== 'future') {
            try {
                $resp = $this->ignite->pairings($year, $weekNo, $baId);
                if (($resp['code'] ?? null) !== ResultCode::OK->value || !is_array($resp['data']['rows'] ?? null)) {
                    throw new \RuntimeException('Invalid pairing response or Ignite code ' . ($resp['code'] ?? 'missing'));
                }
                $rows = $resp['data']['rows'];
                if (count($rows) > 1) {
                    throw new \RuntimeException('Unexpected multiple rows for one tracking centre.');
                }
                if ($rows !== []) {
                    $row = reset($rows);
                    if (!is_array($row) || (string) ($row['member_id'] ?? '') !== (string) $member['member_id']) {
                        throw new \RuntimeException('Pairing row does not match the selected tracking centre.');
                    }
                    $pairingRow = $row;
                    $pairingStatus = 'available';
                } else {
                    $pairingStatus = match ($period['is_settled']) {
                        true => 'no_pairing_record',
                        false => 'pending_settlement',
                        default => 'settlement_unknown',
                    };
                }
            } catch (\Throwable $e) {
                Log::warning('CV counter pairings failed', ['ba_id' => $baId, 'year' => $year, 'week_no' => $weekNo, 'error' => $e->getMessage()]);
            }
        }

        $rankNo = (int) ($member['rank_no'] ?? 0);
        $rankNames = $this->getRankNames();
        $rankName = $rankNames[$rankNo] ?? 'Unranked';
        $weekRankName = isset($pairingRow['rank_no']) ? ($rankNames[(int) $pairingRow['rank_no']] ?? 'Unranked') : null;

        return response()->json([
            'success' => true,
            'data' => [
                'ba_id' => $baId,
                'week' => [
                    'year' => $year,
                    'week_no' => $weekNo,
                    'start_at' => $period['start_at'],
                    'end_at' => $period['end_at'], // exclusive, IST
                    'timezone' => 'Asia/Kolkata',
                    'is_current' => $period['status'] === 'current',
                ],
                'current' => [
                    'cv_left' => $member['cv_left'] ?? null,
                    'cv_right' => $member['cv_right'] ?? null,
                    'floating_cv_left' => $member['floating_cv_left'] ?? null,
                    'floating_cv_right' => $member['floating_cv_right'] ?? null,
                    'total_cv_left' => $member['total_cv_left'] ?? null,
                    'total_cv_right' => $member['total_cv_right'] ?? null,
                    'rank_no' => $rankNo,
                    'rank_name' => $rankName,
                    'total_steps' => $member['total_steps'] ?? null,
                ],
                'weekly_cv' => $weeklyCv,
                'weekly_left_cv' => $weeklyCv['left_cv'],
                'weekly_right_cv' => $weeklyCv['right_cv'],
                'week_result' => $pairingRow ? array_merge($pairingRow, ['rank_name' => $weekRankName]) : null,
                'is_settled' => $period['is_settled'],
                'calendar_is_settled' => $period['calendar_is_settled'],
                'settlement_status' => $period['settlement_status'],
                'pairing_status' => $pairingStatus,
            ],
        ]);
    }

    /** Resolve a sales week from the live Ignite calendar; do not infer settlement from pairing rows. */
    private function getCvCounterSalesWeek(int $year, int $weekNo): array
    {
        $result = [
            'status' => 'calendar_unavailable', 'start_at' => null, 'end_at' => null,
            'is_settled' => null, 'calendar_is_settled' => null, 'settlement_status' => 'unknown',
        ];
        try {
            $resp = $this->ignite->salesCalendar($year);
            if (($resp['code'] ?? null) !== ResultCode::OK->value || !is_array($resp['data']['months'] ?? null)) {
                throw new \RuntimeException('Invalid Ignite sales calendar.');
            }
            foreach ($resp['data']['months'] as $month) {
                foreach ($month['weeks'] ?? [] as $week) {
                    if ((int) ($week['week_no'] ?? 0) !== $weekNo || (int) ($week['year'] ?? $year) !== $year) continue;
                    if (empty($week['start_at']) || empty($week['end_at'])) {
                        throw new \RuntimeException('Missing sales week boundaries.');
                    }
                    $utc8 = new \DateTimeZone('Asia/Singapore');
                    $ist = new \DateTimeZone('Asia/Kolkata');
                    $start = new \DateTimeImmutable($week['start_at'], $utc8);
                    $end = new \DateTimeImmutable($week['end_at'], $utc8);
                    if ($end <= $start) throw new \RuntimeException('Invalid sales week boundaries.');
                    $now = new \DateTimeImmutable('now', $utc8);
                    $rawSettled = is_bool($week['is_settled'] ?? null) ? $week['is_settled'] : null;
                    $status = $now < $start ? 'future' : ($now < $end ? 'current' : 'historical');
                    $settled = $status === 'historical' ? $rawSettled : false;
                    $settlementStatus = $settled === null ? 'unknown' : ($settled ? 'settled' : 'pending');
                    // The supplied calendar marked the current week as settled before its end.
                    if ($status !== 'historical' && $rawSettled === true) {
                        $settlementStatus = 'calendar_conflict';
                        Log::warning('Ignite sales week marked settled before end', ['year' => $year, 'week_no' => $weekNo]);
                    }
                    return [
                        'status' => $status,
                        'start_at' => $start->setTimezone($ist)->format('Y-m-d H:i:s'),
                        'end_at' => $end->setTimezone($ist)->format('Y-m-d H:i:s'),
                        'is_settled' => $settled,
                        'calendar_is_settled' => $rawSettled,
                        'settlement_status' => $settlementStatus,
                    ];
                }
            }
            $result['status'] = 'invalid_week';
        } catch (\Throwable $e) {
            Log::warning('CV counter sales calendar failed', ['year' => $year, 'week_no' => $weekNo, 'error' => $e->getMessage()]);
        }
        return $result;
    }

    /** Sum signed pending network CV for one original sales week and one authorized TC. */
    private function getCvCounterWeeklyCv(string $baId, int $year, int $weekNo, string $periodStatus): array
    {
        $result = [
            'year' => $year, 'week_no' => $weekNo, 'week_label' => sprintf('%d-W%02d', $year, $weekNo),
            'left_cv' => null, 'right_cv' => null, 'total_cv' => null, 'transaction_count' => null,
            'source' => 'ignite_floating_cv_txs', 'scope' => 'pending_network_cv_by_sales_week',
            'status' => 'calendar_unavailable',
        ];
        if ($periodStatus === 'future') {
            $result['status'] = 'future_week';
            return $result;
        }
        if (!in_array($periodStatus, ['current', 'historical'], true)) return $result;

        try {
            $afterId = 0;
            $left = 0.0;
            $right = 0.0;
            $count = 0;
            for ($page = 0; $page < 100; $page++) {
                $resp = $this->ignite->floatingCvTxs($baId, $afterId, 500);
                $data = $resp['data'] ?? [];
                if (($resp['code'] ?? null) !== ResultCode::OK->value || !is_array($data['rows'] ?? null) || !is_bool($data['has_more'] ?? null)) {
                    throw new \RuntimeException('Invalid floating CV response or Ignite code ' . ($resp['code'] ?? 'missing'));
                }
                $lastId = $afterId;
                foreach ($data['rows'] as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    $rowYear = (int) ($row['sales_week']['year'] ?? 0);
                    $rowWeek = (int) ($row['sales_week']['week_no'] ?? 0);
                    $side = (int) ($row['side'] ?? 0);
                    $amount = $row['amount'] ?? null;
                    if ($id <= $lastId || $rowYear < 1 || $rowWeek < 1 || $rowWeek > 53 || !in_array($side, [1, 2], true) || !is_numeric($amount) || !is_finite((float) $amount)) {
                        throw new \RuntimeException('Invalid CV row or pagination cursor.');
                    }
                    $lastId = $id;
                    if ($rowYear !== $year || $rowWeek !== $weekNo) continue;
                    if ($side === 1) $left += (float) $amount;
                    else $right += (float) $amount;
                    $count++;
                }
                if (!$data['has_more']) {
                    $result['transaction_count'] = $count;
                    if ($periodStatus === 'historical' && $count === 0) {
                        $result['status'] = 'historical_unavailable';
                        return $result;
                    }
                    $result['left_cv'] = round($left, 4);
                    $result['right_cv'] = round($right, 4);
                    $result['total_cv'] = round($left + $right, 4);
                    $result['status'] = $periodStatus === 'current' ? 'current_pending' : 'historical_pending_only';
                    return $result;
                }
                if ($lastId <= $afterId) throw new \RuntimeException('CV pagination did not advance.');
                $afterId = $lastId;
            }
            throw new \RuntimeException('CV pagination safety limit reached.');
        } catch (\Throwable $e) {
            Log::warning('CV counter weekly CV failed', ['ba_id' => $baId, 'year' => $year, 'week_no' => $weekNo, 'error' => $e->getMessage()]);
            $result['status'] = 'api_unavailable';
            return $result;
        }
    }

    /**
     * Enrich binary-tree rows with each member's full_name.
     *
     * Lookup order:
     *   1. Local `users` table by base BA ID (e.g. AIA1675197)
     *      → matches -001, -002, -003, -004 ... same user
     *   2. Ignite pendingPlacements (referrals not yet in local DB)
     *   3. Fallback: "Ignite Member"
     *
     * @param  array   $rows      Ignite binaryTree rows
     * @param  string  $mainBaId  Root BA ID (for pendingPlacements lookup)
     * @return array              Rows with full_name added
     */
    private function enrichTreeRowsWithNames(array $rows, string $mainBaId): array
    {
        if (empty($rows)) {
            return $rows;
        }

        // Collect every BA ID from the tree
        $baIds = collect($rows)
            ->pluck('ba_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        // Extract base IDs (strip -001, -002, ...)
        $baseIds = collect($baIds)
            ->map(function ($baId) {
                return preg_replace('/-\d{3,}$/', '', $baId);
            })
            ->unique()
            ->values()
            ->all();

        // 1) Local users lookup by base ID (both full BA and base might be stored)
        //    Try full BA IDs first, then base IDs as fallback
        $localUsers = User::where(function ($q) use ($baIds, $baseIds) {
            $q->whereIn('distributor_id', $baIds)
                ->orWhereIn('distributor_id', $baseIds);
        })
            ->get(['distributor_id', 'full_name'])
            ->keyBy('distributor_id')
            ->all();

        // Map base ID → full_name (whichever form matched)
        $baseNameMap = [];
        foreach ($localUsers as $storedBaId => $userRow) {
            $base = preg_replace('/-\d{3,}$/', '', $storedBaId);
            if (!empty($userRow->full_name)) {
                $baseNameMap[$base] = $userRow->full_name;
            }
        }

        // 2) Ignite pendingPlacements lookup (for names not in local DB)
        $igniteBaseNames = [];
        $missingBaIds    = [];

        foreach ($baIds as $baId) {
            $base = preg_replace('/-\d{3,}$/', '', $baId);
            if (!isset($baseNameMap[$base])) {
                $missingBaIds[] = $baId;
            }
        }

        if (!empty($missingBaIds)) {
            try {
                $pendingResp = $this->ignite->pendingPlacements($mainBaId);
                if (($pendingResp['code'] ?? null) === ResultCode::OK->value) {
                    foreach (($pendingResp['data']['rows'] ?? []) as $pRow) {
                        $pBaId = $pRow['ba_id'] ?? null;
                        $pName = $pRow['fullname'] ?? null;
                        if ($pBaId && $pName) {
                            $pBase = preg_replace('/-\d{3,}$/', '', $pBaId);
                            $igniteBaseNames[$pBase] = $pName;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('pendingPlacements failed in tree enrichment', [
                    'main_ba_id' => $mainBaId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        // 3) Attach full_name to each row — match by BASE ID
        foreach ($rows as &$row) {
            $baId = $row['ba_id'] ?? null;

            if (!$baId) {
                $row['full_name'] = null;
                continue;
            }

            $base = preg_replace('/-\d{3,}$/', '', $baId);

            $row['full_name'] = $baseNameMap[$base]
                ?? $igniteBaseNames[$base]
                ?? 'Unknown Member';
        }
        unset($row);

        return $rows;
    }

    /**
     * Resolve display names of many base BA IDs at once.
     *
     * Returns: [base_id => full_name|null]
     *   1. Local `users` table (tries both base and "-001" form)
     *   2. Ignite pendingPlacements (referrals not yet in local DB)
     *   3. null (name not found anywhere)
     *
     * @param  array   $baseIds   e.g. ["AIA1675197", "AIA2325349"]
     * @param  string  $mainBaId  root BA ID for pendingPlacements lookup
     * @return array
     */
    private function resolveBaseOwnerNames(array $baseIds, string $mainBaId): array
    {
        if (empty($baseIds)) {
            return [];
        }

        $baseIds = array_values(array_unique($baseIds));
        $result  = array_fill_keys($baseIds, null);

        // Build candidate IDs: base + "-001"
        $candidates = [];
        foreach ($baseIds as $base) {
            $candidates[] = $base;
            $candidates[] = $base . '-001';
        }

        // 1) Local DB
        $localUsers = User::whereIn('distributor_id', $candidates)
            ->whereNotNull('full_name')
            ->get(['distributor_id', 'full_name']);

        foreach ($localUsers as $u) {
            $base = preg_replace('/-\d{3,}$/', '', $u->distributor_id);
            if (in_array($base, $baseIds, true) && !empty($u->full_name)) {
                $result[$base] = $u->full_name;
            }
        }

        // 2) Ignite pendingPlacements — only for missing ones
        $missing = array_keys(array_filter($result, fn($v) => $v === null));

        if (!empty($missing)) {
            try {
                $pendingResp = $this->ignite->pendingPlacements($mainBaId);
                if (($pendingResp['code'] ?? null) === ResultCode::OK->value) {
                    foreach (($pendingResp['data']['rows'] ?? []) as $pRow) {
                        $pBaId = $pRow['ba_id'] ?? null;
                        $pName = $pRow['fullname'] ?? null;
                        if (!$pBaId || !$pName) {
                            continue;
                        }
                        $pBase = preg_replace('/-\d{3,}$/', '', $pBaId);
                        if (in_array($pBase, $missing, true) && empty($result[$pBase])) {
                            $result[$pBase] = $pName;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('pendingPlacements failed in resolveBaseOwnerNames', [
                    'main_ba_id' => $mainBaId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    private function addTreeExpansionTokens(
    array $rows,
    User $user,
    string $mainBaId,
    int $baseLevel = 0
): array {

    foreach ($rows as &$row) {

        $baId = $row['ba_id'] ?? null;

        $level = (int) ($row['level'] ?? 0);

        $row['global_level'] = $baseLevel + $level;

        $row['display_ba_id'] = $baId
            ? preg_replace('/(?:-\d{3,})+$/', '', $baId)
            : null;

        $row['can_expand'] = !empty($baId) && (
            !empty($row['far_left_id']) ||
            !empty($row['far_right_id'])
        );

        $row['expansion_token'] = null;

        if (!$row['can_expand']) {
            continue;
        }

        $token = \Illuminate\Support\Str::random(64);

        Cache::put(
            'genealogy_expand:' . hash('sha256', $token),
            [
                'user_id' => $user->id,
                'main_ba_id' => $mainBaId,
                'ba_id' => $baId,
                'member_id' => $row['member_id'] ?? null,
                'global_level' => $row['global_level'],
            ],
            now()->addMinutes(30)
        );

        $row['expansion_token'] = $token;
    }

    unset($row);

    return $rows;
}

public function expandTree(Request $request)
{
    try {

        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (empty($user->distributor_id)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not registered on Ignite yet.',
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Request
        |--------------------------------------------------------------------------
        */

        $validator = Validator::make($request->all(), [
            'ba_id' => 'required|string|max:100',
            'depth' => 'nullable|integer|min:1|max:5',
            'expansion_token' => 'required|string|size:64',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $mainBaId = $this->normalizeMainBaId(
            $user->distributor_id
        );

        /*
        |--------------------------------------------------------------------------
        | Preserve Selected Tracking Centre
        |--------------------------------------------------------------------------
        */

        $selectedBaId = strtoupper(
            trim($request->ba_id)
        );

        $depth = (int) ($request->depth ?? 5);

        /*
        |--------------------------------------------------------------------------
        | Verify Expansion Access
        |--------------------------------------------------------------------------
        */

        $cacheKey = 'genealogy_expand:' . hash(
            'sha256',
            $request->expansion_token
        );

        $access = Cache::get($cacheKey);

        if (
            !$access ||
            (int) ($access['user_id'] ?? 0) !== (int) $user->id ||
            ($access['main_ba_id'] ?? null) !== $mainBaId ||
            ($access['ba_id'] ?? null) !== $selectedBaId
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired tree expansion access. Please refresh your tree.',
            ], 403);
        }

        $baseLevel = (int) ($access['global_level'] ?? 0);

        /*
        |--------------------------------------------------------------------------
        | Fetch Selected Distributor / TC Tree
        |--------------------------------------------------------------------------
        */

        $response = $this->ignite->binaryTree(
            $selectedBaId,
            $depth
        );

        if (
            (string) ($response['code'] ?? '') !==
            (string) ResultCode::OK->value
        ) {
            return response()->json([
                'success' => false,
                'message' => $response['msg']
                    ?? 'Failed to expand binary tree.',
                'code' => $response['code'] ?? null,
            ], 422);
        }

        $rows = $response['data']['rows'] ?? [];

        /*
        |--------------------------------------------------------------------------
        | Verify Returned Root
        |--------------------------------------------------------------------------
        */

        $root = collect($rows)->firstWhere('level', 0);

        if (
            !$root ||
            ($root['ba_id'] ?? null) !== $selectedBaId ||
            (string) ($root['member_id'] ?? '') !==
            (string) ($access['member_id'] ?? '')
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid binary subtree response.',
            ], 502);
        }

        /*
        |--------------------------------------------------------------------------
        | Add Names And TC Labels
        |--------------------------------------------------------------------------
        */

        $rows = $this->enrichTreeRowsWithNames(
            $rows,
            $mainBaId
        );

        $rows = $this->addTcLabels($rows);

        /*
        |--------------------------------------------------------------------------
        | Generate Tokens For Further Expansion
        |--------------------------------------------------------------------------
        */

        $rows = $this->addTreeExpansionTokens(
            $rows,
            $user,
            $mainBaId,
            $baseLevel
        );

        $root = collect($rows)->firstWhere('level', 0);

        /*
        |--------------------------------------------------------------------------
        | CV Details Of Selected Tracking Centre
        |--------------------------------------------------------------------------
        */

        $member = $this->fetchMemberDetails(
            $selectedBaId
        );

        // Fallback to Ignite binaryTree root data
        if (empty($member)) {
            $member = $root;
        }

        $settledLeft = (float) ($member['cv_left'] ?? 0);

        $settledRight = (float) ($member['cv_right'] ?? 0);

        $floatingLeft = (float) (
            $member['floating_cv_left'] ?? 0
        );

        $floatingRight = (float) (
            $member['floating_cv_right'] ?? 0
        );

        $leftVolume = $settledLeft + $floatingLeft;

        $rightVolume = $settledRight + $floatingRight;

        /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,
            'data' => [

                'root' => $root,

                'rows' => array_values($rows),

                'selected_ba_id' => $selectedBaId,

                'left_volume' => number_format(
                    $leftVolume, 4, '.', ''
                ),

                'right_volume' => number_format(
                    $rightVolume, 4, '.', ''
                ),

                'weaker_leg' => $this->getWeakerLeg(
                    $leftVolume,
                    $rightVolume
                ),

                'depth' => $depth,

                'base_level' => $baseLevel,

                'max_global_level' => collect($rows)
                    ->max('global_level') ?? $baseLevel,

                'total_nodes' => count($rows),

                'cv_settled_left' => number_format(
                    $settledLeft, 4, '.', ''
                ),

                'cv_settled_right' => number_format(
                    $settledRight, 4, '.', ''
                ),

                'cv_floating_left' => number_format(
                    $floatingLeft, 4, '.', ''
                ),

                'cv_floating_right' => number_format(
                    $floatingRight, 4, '.', ''
                ),
            ],
        ]);

    } catch (\Throwable $e) {

        Log::error('[Ignite][ExpandTree] Failed', [
            'user_id' => Auth::id(),
            'ba_id' => $request->ba_id,
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Unable to expand binary tree right now.',
        ], 503);
    }
}

public function binarySearch(Request $request)
{
    $user = Auth::user();

    if (!$user || !$user->distributor_id) {
        return response()->json([
            'success' => false,
            'message' => 'Distributor not registered.',
        ], 422);
    }

    $validated = $request->validate([
        'query' => 'required|string|min:2|max:100',
    ]);

    $query = trim($validated['query']);

    $baQuery = strtoupper($query);

    $mainBaId = $this->normalizeMainBaId(
        $user->distributor_id
    );

    if (mb_strlen($query) < 2) {
        return response()->json([
            'success' => false,
            'message' => 'Enter at least 2 characters.',
        ], 422);
    }

    try {

        /*
        |--------------------------------------------------------------------------
        | 1. Search Member From Local Database
        |--------------------------------------------------------------------------
        */

        $ownerIds = [
            $baQuery,
            $baQuery . '-001',
        ];

        // Resolve local owner for additional tracking centres.
        $base = $baQuery;

        while (
            preg_match('/^(.*\d)-\d{3,}$/', $base, $matches)
        ) {
            $base = $matches[1];

            $ownerIds[] = $base;
            $ownerIds[] = $base . '-001';
        }

        $exactUser = User::whereIn(
            'distributor_id',
            array_unique($ownerIds)
        )->first([
            'distributor_id',
            'full_name',
        ]);

        $candidates = collect();

        if ($exactUser) {

            $candidates->push([
                'ba_id' => $baQuery,
                'full_name' => $exactUser->full_name,
                'matched_by' => 'ba_id',
            ]);

        } else {

            // First try exact full name.
            $members = User::query()
                ->whereNotNull('distributor_id')
                ->where('distributor_id', '!=', '')
                ->whereRaw(
                    'LOWER(full_name) = ?',
                    [mb_strtolower($query)]
                )
                ->limit(11)
                ->get([
                    'distributor_id',
                    'full_name',
                ]);

            // If exact name not found, try partial name.
            if ($members->isEmpty()) {

                $keyword = addcslashes(
                    mb_strtolower($query),
                    '\\%_'
                );

                $members = User::query()
                    ->whereNotNull('distributor_id')
                    ->where('distributor_id', '!=', '')
                    ->whereRaw(
                        'LOWER(full_name) LIKE ?',
                        ['%' . $keyword . '%']
                    )
                    ->limit(11)
                    ->get([
                        'distributor_id',
                        'full_name',
                    ]);
            }

            if ($members->count() > 10) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter the full name or BA ID for a more specific search.',
                ], 422);
            }

            $candidates = $members->map(function ($member) {
                return [
                    'ba_id' => $this->normalizeMainBaId(
                        $member->distributor_id
                    ),
                    'full_name' => $member->full_name,
                    'matched_by' => 'name',
                ];
            });
        }

        if ($candidates->isEmpty()) {
            return response()->json([
                'success' => true,
                'found' => false,
                'search_complete' => true,
                'message' => 'Member not found in your binary network.',
                'data' => [],
                'total' => 0,
                'next_cursor' => null,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | 2. Resolve Ignite Member Details
        |--------------------------------------------------------------------------
        */

        $memberCache = [];

        $deadline = microtime(true) + 15;

        $getMember = function ($baId) use (
            &$memberCache,
            $deadline
        ) {

            $key = strtoupper(trim($baId));

            if (array_key_exists($key, $memberCache)) {
                return $memberCache[$key];
            }

            if (microtime(true) > $deadline) {
                throw new \RuntimeException(
                    'Binary hierarchy verification timed out.'
                );
            }

            $response = $this->ignite->memberDetails(
                $key
            );

            $code = (string) ($response['code'] ?? '');

            if (
                $code ===
                (string) ResultCode::MEMBER_NOT_FOUND->value
            ) {
                return $memberCache[$key] = null;
            }

            if (
                $code !== (string) ResultCode::OK->value
            ) {
                throw new \RuntimeException(
                    'Unable to verify Ignite member.'
                );
            }

            $member = $response['data'] ?? [];

            if (
                empty($member['member_id']) ||
                empty($member['ba_id'])
            ) {
                throw new \RuntimeException(
                    'Invalid Ignite member details.'
                );
            }

            $returnedBaId = strtoupper(
                $member['ba_id']
            );

            if (
                $returnedBaId !== $key &&
                $returnedBaId !== $key . '-001' &&
                $returnedBaId . '-001' !== $key
            ) {
                throw new \RuntimeException(
                    'Invalid Ignite BA ID response.'
                );
            }

            return $memberCache[$key] = $member;
        };

        /*
        |--------------------------------------------------------------------------
        | 3. Resolve Logged-In Distributor
        |--------------------------------------------------------------------------
        */

        $root = $getMember($mainBaId);

        if (!$root) {
            throw new \RuntimeException(
                'Unable to resolve distributor root.'
            );
        }

        $rootMemberId = (string) $root['member_id'];

        /*
        |--------------------------------------------------------------------------
        | 4. Reverse Binary Hierarchy Verification
        |--------------------------------------------------------------------------
        */

        foreach ($candidates as $candidate) {

            $member = $getMember(
                $candidate['ba_id']
            );

            if (!$member) {
                continue;
            }

            $current = $member;

            $path = [];

            $visited = [];

            $verified = false;

            while ($current) {

                $currentMemberId = (string) (
                    $current['member_id']
                );

                if (isset($visited[$currentMemberId])) {
                    throw new \RuntimeException(
                        'Circular binary hierarchy detected.'
                    );
                }

                $visited[$currentMemberId] = true;

                $path[] = [
                    'ba_id' => $current['ba_id'],
                    'member_id' => $current['member_id'],
                    'binary_side' => $current['binary_side'] ?? null,
                ];

                // Logged-in distributor reached.
                if ($currentMemberId === $rootMemberId) {

                    $verified = true;

                    break;
                }

                $parentBaId = $current[
                    'binary_parent_ba_id'
                ] ?? null;

                $parentMemberId = $current[
                    'binary_parent_id'
                ] ?? null;

                // Reached top without finding logged-in distributor.
                if (
                    empty($parentBaId) &&
                    empty($parentMemberId)
                ) {
                    break;
                }

                if (
                    empty($parentBaId) ||
                    empty($parentMemberId)
                ) {
                    throw new \RuntimeException(
                        'Incomplete binary parent details.'
                    );
                }

                $parent = $getMember(
                    $parentBaId
                );

                if (
                    !$parent ||
                    (string) ($parent['member_id'] ?? '') !==
                    (string) $parentMemberId
                ) {
                    throw new \RuntimeException(
                        'Invalid binary parent response.'
                    );
                }

                $current = $parent;
            }

            // Do not return members outside the logged-in tree.
            if (!$verified) {
                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | 5. Calculate Global Level And Path
            |--------------------------------------------------------------------------
            */

            $path = array_values(
                array_reverse($path)
            );

            $globalLevel = count($path) - 1;

            foreach ($path as $index => &$pathNode) {

                $pathNode['global_level'] = $index;

                if ($index === 0) {
                    $pathNode['binary_side'] = null;
                }
            }

            unset($pathNode);

            /*
            |--------------------------------------------------------------------------
            | 6. Fetch Matched Binary Node
            |--------------------------------------------------------------------------
            */

            $treeResponse = $this->ignite->binaryTree(
                $member['ba_id'],
                1
            );

            if (
                (string) ($treeResponse['code'] ?? '') !==
                (string) ResultCode::OK->value
            ) {
                throw new \RuntimeException(
                    'Unable to load matched binary node.'
                );
            }

            $rows = $treeResponse['data']['rows'] ?? [];

            $matchedRoot = collect($rows)
                ->firstWhere('level', 0);

            if (
                !$matchedRoot ||
                (string) ($matchedRoot['member_id'] ?? '') !==
                (string) $member['member_id']
            ) {
                throw new \RuntimeException(
                    'Invalid matched binary node.'
                );
            }

            $matchedRoot['full_name'] = $candidate['full_name'];

            $matched = [$matchedRoot];

            /*
            |--------------------------------------------------------------------------
            | 7. Add TC Labels And Expansion Token
            |--------------------------------------------------------------------------
            */

            $matched = $this->addTcLabels(
                $matched
            );

            $matched = $this->addTreeExpansionTokens(
                $matched,
                $user,
                $mainBaId,
                $globalLevel
            );

            /*
            |--------------------------------------------------------------------------
            | 8. Final Search Response
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'success' => true,

                'found' => true,

                'search_complete' => true,

                'message' => 'Member found successfully.',

                'matched_by' => $candidate['matched_by'],

                'global_level' => $globalLevel,

                'data' => array_values($matched),

                'path' => $path,

                'total' => count($matched),

                'next_cursor' => null,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Member Not Found Within Binary Network
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,
            'found' => false,
            'search_complete' => true,
            'message' => 'Member not found in your binary network.',
            'data' => [],
            'total' => 0,
            'next_cursor' => null,
        ]);

    } catch (\Throwable $e) {

        Log::error('[Ignite][BinarySearch] Failed', [
            'user_id' => $user->id,
            'main_ba_id' => $mainBaId,
            'error' => $e->getMessage(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'search_complete' => false,
            'message' => 'Unable to verify the binary hierarchy. Please try again.',
        ], 503);
    }
}

}