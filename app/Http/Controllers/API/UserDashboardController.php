<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Wishlist;
use App\Models\Cart;
use App\Models\Product;
use App\Models\OrderLine;
use App\Models\ProductReview;
use App\Models\User;
use App\Services\DistributorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Sdks\Partner\IgniteClient;
use Laravel\Sanctum\PersonalAccessToken;
use App\Sdks\Partner\ResultCode;
use Illuminate\Support\Facades\Http;

class UserDashboardController extends Controller
{
    protected DistributorService $distributorService;
    protected IgniteClient $ignite;

    public function __construct(
        DistributorService $distributorService,
        IgniteClient $ignite
    ) {
        $this->distributorService = $distributorService;
        $this->ignite = $ignite;
    }



    public function getPincode($pincode)
    {
        try {
            // Validate 6-digit Indian pincode
            if (!preg_match('/^[1-9][0-9]{5}$/', (string) $pincode)) {
                return response()->json([
                    [
                        'Message' => 'Invalid pincode.',
                        'Status' => 'Error',
                        'PostOffice' => null,
                    ]
                ], 422);
            }

            $url = "https://api.postalpincode.in/pincode/{$pincode}";

            try {
                $response = Http::acceptJson()
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0',
                    ])
                    ->connectTimeout(15)
                    ->timeout(30)
                    ->retry(2, 1000)
                    ->get($url);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {

                Log::error('Pincode API Connection Failed', [
                    'pincode' => $pincode,
                    'url' => $url,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    [
                        'Message' => 'Unable to connect to pincode service.',
                        'Status' => 'Error',
                        'PostOffice' => null,
                    ]
                ], 503);
            }

            if (!$response->successful()) {

                Log::error('Pincode API HTTP Error', [
                    'pincode' => $pincode,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return response()->json([
                    [
                        'Message' => 'Unable to fetch pincode details.',
                        'Status' => 'Error',
                        'PostOffice' => null,
                    ]
                ], 502);
            }

            // Return exact original API response
            return response($response->body(), 200)
                ->header('Content-Type', 'application/json');
        } catch (\Throwable $e) {

            Log::error('Pincode API failed', [
                'pincode' => $pincode,
                'exception' => get_class($e),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                [
                    'Message' => 'Pincode service temporarily unavailable.',
                    'Status' => 'Error',
                    'PostOffice' => null,
                ]
            ], 503);
        }
    }


    public function verifyEmail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = User::where('email', $request->email)
            ->where('is_registered', true)
            ->first();

        if (!$user) {
            return response()->json([
                'status'  => false,
                'message' => 'This email is not registered. Please check your email or sign up.',
            ], 404);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Email verified successfully. Please enter your password.',
        ], 200);
    }

    /**
     * Display the user dashboard.
     */
    // public function dashboard(Request $request)
    // {
    //     $user = $request->user();
    //     $userId = $user->id;

    //     $stats = $this->getUserStats($userId);
    //     $latestOrder = $this->getLatestOrder($userId);
    //     $recentActivity = $this->getRecentActivity($userId);
    //     $wishlistItems = $this->getWishlistItems($userId);
    //     $cartItems = $this->getCartItems($userId);

    //     $igniteData = null;
    //     $salesCalendar = null;

    //     if ($user->isDistributor() && $user->distributor_id) {
    //         // Weekly CV is selected by Ignite sales year and week, not by the live balance.
    //         $validator = Validator::make($request->query(), [
    //             'year' => 'sometimes|required|integer|min:2000|max:2100',
    //             'week_no' => 'sometimes|required|integer|min:1|max:53',
    //         ]);
    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => $validator->errors()->first(),
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         $selectedYear = (int) $request->query('year', now()->year);
    //         $selectedWeekNo = $request->query('week_no') !== null
    //             ? (int) $request->query('week_no') : null;
    //         $salesCalendar = $this->getSalesCalendar($selectedYear);
    //         $currentWeek = $this->findWeeklyCvPeriod($salesCalendar);

    //         // Ignite sales years can extend into the next calendar year.
    //         if ($request->query('year') === null && !$currentWeek) {
    //             $previousCalendar = $this->getSalesCalendar($selectedYear - 1);
    //             $previousCurrent = $this->findWeeklyCvPeriod($previousCalendar);
    //             if ($previousCurrent) {
    //                 $salesCalendar = $previousCalendar;
    //                 $selectedYear = (int) ($previousCalendar['year'] ?? ($selectedYear - 1));
    //                 $currentWeek = $previousCurrent;
    //             }
    //         }

    //         $selectedWeek = $selectedWeekNo !== null
    //             ? $this->findWeeklyCvPeriod($salesCalendar, $selectedWeekNo)
    //             : $currentWeek;

    //         if ($salesCalendar && $selectedWeekNo !== null && !$selectedWeek) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Invalid Ignite sales week for the selected year.',
    //             ], 422);
    //         }

    //         $selectedWeekNo = $selectedWeekNo ?? ($selectedWeek['week_no'] ?? null);
    //         $igniteData = $this->getIgniteMemberDetails(
    //             $user->distributor_id, $selectedYear, $selectedWeekNo, $selectedWeek
    //         );
    //         if ($igniteData === null) {
    //             $unavailable = $this->emptyWeeklyDashboardEarnings(
    //                 $selectedYear, $selectedWeekNo, 'member_unavailable'
    //             );
    //             $igniteData = [
    //                 'retail_profit_usd' => null,
    //                 'retail_profit_inr' => null,
    //                 'weekly_pairing_usd' => null,
    //                 'weekly_pairing_inr' => null,
    //                 'weekly_earnings' => $unavailable,
    //             ];
    //         }
    //         $weeklyBuckets = $selectedWeek
    //             ? $this->getFloatingCvBySalesWeek($user->distributor_id) : null;
    //         $weeklyCv = $this->buildWeeklyCvResult(
    //             $selectedYear, $selectedWeekNo, $selectedWeek, $weeklyBuckets
    //         );

    //         // Additive fields: never replace the existing lifetime/floating balances.
    //         $igniteData['weekly_cv'] = $weeklyCv;
    //         $igniteData['weekly_left_cv'] = $weeklyCv['left_cv'];
    //         $igniteData['weekly_right_cv'] = $weeklyCv['right_cv'];

    //         // ----------  TDS summary ----------
    //         $profile     = \App\Models\DistributorProfile::where('user_id', $user->id)->first();
    //         $gstIn       = $profile?->gst_in;
    //         $panVerified = (bool) ($profile?->pan_verified ?? false);

    //         $normalizedGst = strtoupper(trim((string) $gstIn));

    //         $isValidGst = !empty($normalizedGst)
    //             && $normalizedGst !== 'URP'
    //             && preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $normalizedGst);

    //         $tdsRate    = ($isValidGst && $panVerified) ? 0.02 : 0.20;
    //         $tdsSection = $isValidGst ? '194-O' : '194J';

    //         $igniteData['tds_summary'] = [
    //             'gst_in'       => $gstIn,
    //             'pan_verified' => $panVerified,
    //             'section'      => $tdsSection,
    //             'applied_rate' => round($tdsRate * 100, 2),
    //             'reason'       => $isValidGst
    //                 ? ($panVerified ? 'Valid GSTIN + verified PAN' : 'Valid GSTIN but PAN not verified')
    //                 : 'GSTIN missing, invalid or URP',
    //             'action_hint'  => $isValidGst
    //                 ? null
    //                 : 'Update your GSTIN to reduce TDS from 20% to 2%',
    //         ];
    //     }

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'user' => [
    //             'name' => $user->full_name,
    //             'email' => $user->email,
    //             'account_type' => $user->account_type,
    //             'ba_id' => $user->distributor_id
    //                 ? preg_replace('/-\d+$/', '', $user->distributor_id)
    //                 : null,
    //             'distributor_id' => $user->distributor_id
    //                 ? preg_replace('/-\d+$/', '', $user->distributor_id)
    //                 : null,
    //             'member_since' => $user->created_at->format('Y'),
    //         ],
    //             'currency' => [
    //                 'base'    => 'USD',
    //                 'display' => 'INR',
    //             ],
    //             'stats' => $stats,
    //             'latest_order' => $latestOrder,
    //             'recent_activity' => $recentActivity,
    //             'wishlist' => $wishlistItems,
    //             'cart' => $cartItems,
    //             'ignite' => $igniteData,
    //             'sales_calendar' => $salesCalendar,
    //         ]
    //     ]);
    // }
    
    public function dashboard(Request $request)
    {
        $user = $request->user();
        $userId = $user->id;
    
        $stats = $this->getUserStats($userId);
        $latestOrder = $this->getLatestOrder($userId);
        $recentActivity = $this->getRecentActivity($userId);
        $wishlistItems = $this->getWishlistItems($userId);
        $cartItems = $this->getCartItems($userId);
    
        $igniteData = null;
        $salesCalendar = null;
    
        if ($user->isDistributor() && $user->distributor_id) {
    
            $validator = Validator::make($request->query(), [
                'year' => 'sometimes|required|integer|min:2000|max:2100',
                'week_no' => 'sometimes|required|integer|min:1|max:53',
            ]);
    
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }
    
            $selectedYear = (int) $request->query('year', now()->year);
    
            $selectedWeekNo = $request->query('week_no') !== null
                ? (int) $request->query('week_no')
                : null;
    
            $salesCalendar = $this->getSalesCalendar($selectedYear);
    
            $currentWeek = $this->findWeeklyCvPeriod($salesCalendar);
    
            // Ignite sales years can extend into the next calendar year.
            if ($request->query('year') === null && !$currentWeek) {
    
                $previousCalendar = $this->getSalesCalendar(
                    $selectedYear - 1
                );
    
                $previousCurrent = $this->findWeeklyCvPeriod(
                    $previousCalendar
                );
    
                if ($previousCurrent) {
                    $salesCalendar = $previousCalendar;
    
                    $selectedYear = (int) (
                        $previousCalendar['year']
                        ?? ($selectedYear - 1)
                    );
    
                    $currentWeek = $previousCurrent;
                }
            }
    
            $selectedWeek = $selectedWeekNo !== null
                ? $this->findWeeklyCvPeriod(
                    $salesCalendar,
                    $selectedWeekNo
                )
                : $currentWeek;
    
            if (
                $salesCalendar &&
                $selectedWeekNo !== null &&
                !$selectedWeek
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid Ignite sales week for the selected year.',
                ], 422);
            }
    
            $selectedWeekNo = $selectedWeekNo
                ?? ($selectedWeek['week_no'] ?? null);
    
            // ==================================================
            // IGNITE MEMBER DETAILS
            // ==================================================
    
            $igniteData = $this->getIgniteMemberDetails(
                $user->distributor_id,
                $selectedYear,
                $selectedWeekNo,
                $selectedWeek
            );
    
            if ($igniteData === null) {
    
                $unavailable = $this->emptyWeeklyDashboardEarnings(
                    $selectedYear,
                    $selectedWeekNo,
                    'member_unavailable'
                );
    
                $igniteData = [
                    'retail_profit_usd' => null,
                    'retail_profit_inr' => null,
                    'weekly_pairing_usd' => null,
                    'weekly_pairing_inr' => null,
                    'weekly_earnings' => $unavailable,
    
                    'cash_bal' => null,
                    'cash_bal_usd' => null,
                    'cash_bal_inr' => null,
                ];
            }
    
            // ==================================================
            // WEEKLY CV
            // ==================================================
    
            $weeklyBuckets = $selectedWeek
                ? $this->getFloatingCvBySalesWeek(
                    $user->distributor_id
                )
                : null;
    
            $weeklyCv = $this->buildWeeklyCvResult(
                $selectedYear,
                $selectedWeekNo,
                $selectedWeek,
                $weeklyBuckets
            );
    
            $igniteData['weekly_cv'] = $weeklyCv;
            $igniteData['weekly_left_cv'] = $weeklyCv['left_cv'];
            $igniteData['weekly_right_cv'] = $weeklyCv['right_cv'];
    
            // ==================================================
            // TDS - SAME AS COMMISSION EXPORT
            // ==================================================
    
            $profile = \App\Models\DistributorProfile::where(
                'user_id',
                $userId
            )->first();
    
            $gstIn = $profile?->gst_in;
            $panVerified = (bool) ($profile?->pan_verified ?? false);
    
            $panNumber = trim(
                (string) $user->complete_pan_card
            );
    
            $panHash = trim(
                (string) ($profile?->pan_hash ?? '')
            );
    
            $hasPan = (
                $panNumber !== '' &&
                $panNumber !== '-'
            ) || (
                $panHash !== '' &&
                $panHash !== '-'
            );
    
            // Same deduction rates as commission export.
            $tdsRate = $hasPan ? 0.02 : 0.20;
            $tdsSection = $hasPan ? '194-O' : '194J';
    
            // ==================================================
            // PRESERVE ACTUAL IGNITE WALLET BALANCE
            // ==================================================
    
            $igniteData['wallet_cash_bal'] =
                $igniteData['cash_bal'] ?? null;
    
            $igniteData['wallet_cash_bal_usd'] =
                $igniteData['cash_bal_usd'] ?? null;
    
            $igniteData['wallet_cash_bal_inr'] =
                $igniteData['cash_bal_inr'] ?? null;
    
            // ==================================================
            // SELECTED WEEK CASH COMMISSION
            // ==================================================
    
            $weeklyEarnings = $igniteData['weekly_earnings'] ?? [];
    
            // Existing frontend keys continue to work; cash earning widgets now
            // show net selected-week commission. The gross ledger remains available.
            $this->applyWeeklyEarningDeductions($igniteData, $tdsRate);

            $rawCashUsd = $weeklyEarnings['weekly_cash_usd'] ?? null;
            $rawCashInr = $weeklyEarnings['weekly_cash_inr'] ?? null;
    
            $grossCashUsd = null;
            $grossCashInr = null;
    
            $tdsCashUsd = null;
            $tdsCashInr = null;
    
            $netCashUsd = null;
            $netCashInr = null;
    
            // ---------- Weekly USD cash ----------
    
            if (
                is_numeric($rawCashUsd) &&
                is_finite((float) $rawCashUsd)
            ) {
                $grossCashUsd = round((float) $rawCashUsd, 4);
    
                $tdsCashUsd = round(
                    max(0, $grossCashUsd) * $tdsRate,
                    4
                );
    
                $netCashUsd = round(
                    $grossCashUsd - $tdsCashUsd,
                    4
                );
            }
    
            // ---------- Weekly INR cash ----------
    
            if (
                is_numeric($rawCashInr) &&
                is_finite((float) $rawCashInr)
            ) {
                $grossCashInr = round((float) $rawCashInr, 2);
    
                $tdsCashInr = round(
                    max(0, $grossCashInr) * $tdsRate,
                    2
                );
    
                $netCashInr = round(
                    $grossCashInr - $tdsCashInr,
                    2
                );
            }
    
            // ==================================================
            // EXISTING CASH KEYS - SELECTED WEEK NET COMMISSION
            // ==================================================
    
            $igniteData['cash_bal'] = $netCashUsd;
            $igniteData['cash_bal_usd'] = $netCashUsd;
            $igniteData['cash_bal_inr'] = $netCashInr;
    
            // Gross weekly commission
            $igniteData['cash_bal_gross_usd'] = $grossCashUsd;
            $igniteData['cash_bal_gross_inr'] = $grossCashInr;
    
            // Weekly deduction
            $igniteData['cash_bal_tds_usd'] = $tdsCashUsd;
            $igniteData['cash_bal_tds_inr'] = $tdsCashInr;
    
            // Final net weekly commission
            $igniteData['cash_bal_net_usd'] = $netCashUsd;
            $igniteData['cash_bal_net_inr'] = $netCashInr;
    
            // ==================================================
            // SELECTED WEEK INFORMATION
            // ==================================================
    
            $igniteData['cash_balance_period'] = [
                'year' => $selectedYear,
                'week_no' => $selectedWeekNo,
    
                'week_label' => $selectedWeekNo !== null
                    ? sprintf('%d-W%02d', $selectedYear, $selectedWeekNo)
                    : null,
    
                'start' => $selectedWeek['start'] ?? null,
                'end' => $selectedWeek['end'] ?? null,
    
                'transaction_count' =>
                    $weeklyEarnings['weekly_cash_transaction_count'] ?? null,
    
                'status' =>
                    $weeklyEarnings['status'] ?? 'unavailable',
    
                'calculation_basis' =>
                    'gross_positive_cash_commission_by_transaction_date',
            ];
    
            // ==================================================
            // TDS SUMMARY
            // ==================================================
    
            $igniteData['tds_summary'] = [
                'gst_in' => $gstIn,
                'pan_verified' => $panVerified,
                'has_pan' => $hasPan,
    
                'section' => $tdsSection,
                'applied_rate' => round($tdsRate * 100, 2),
    
                'reason' => $hasPan
                    ? 'PAN available'
                    : 'PAN not available',
    
                'action_hint' => $hasPan
                    ? null
                    : 'Update your PAN to reduce TDS from 20% to 2%',
    
                'year' => $selectedYear,
                'week_no' => $selectedWeekNo,
    
                'gross_cash_usd' => $grossCashUsd,
                'gross_cash_inr' => $grossCashInr,
    
                'deduction_usd' => $tdsCashUsd,
                'deduction_inr' => $tdsCashInr,
    
                'net_cash_usd' => $netCashUsd,
                'net_cash_inr' => $netCashInr,
    
                'is_estimated' => true,
            ];
        }
    
        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'name' => $user->full_name,
                    'email' => $user->email,
                    'account_type' => $user->account_type,
    
                    'ba_id' => $user->distributor_id
                        ? preg_replace('/-\d+$/', '', $user->distributor_id)
                        : null,
    
                    'distributor_id' => $user->distributor_id
                        ? preg_replace('/-\d+$/', '', $user->distributor_id)
                        : null,
    
                    'member_since' => $user->created_at->format('Y'),
                ],
    
                'currency' => [
                    'base' => 'USD',
                    'display' => 'INR',
                ],
    
                'stats' => $stats,
                'latest_order' => $latestOrder,
                'recent_activity' => $recentActivity,
                'wishlist' => $wishlistItems,
                'cart' => $cartItems,
                'ignite' => $igniteData,
                'sales_calendar' => $salesCalendar,
            ]
        ]);
    }

    /**
     * Get Ignite member details (rank, CV, balances) for a distributor.
     * All USD money fields now carry an INR equivalent.
     */
    private function getIgniteMemberDetails(
        string $baId,
        int $year,
        ?int $weekNo,
        ?array $week
    ): ?array
    {
        try {
            $response = $this->ignite->memberDetails($baId);

            if ($response['code'] !== ResultCode::OK->value) {
                return null;
            }

            $data = $response['data'];

            $usdRate = (float) Cache::remember('usd_to_inr_rate', 3600, function () {
                return \App\Models\Setting::where('group', 'exchange_rate')
                    ->where('key', 'usd_to_inr')
                    ->value('value') ?: 0;
            });

            $planResp = Cache::remember('ignite_plan_ranks', 3600, function () {
                try {
                    $resp = $this->ignite->planRanks();
                    return ($resp['code'] ?? null) === ResultCode::OK->value
                        ? ($resp['data']['plan'] ?? [])
                        : [];
                } catch (\Throwable $e) {
                    return [];
                }
            });

            $yellowSmallRate = (float) ($planResp['yellow_usd_small'] ?? 30);
            $yellowLargeRate = (float) ($planResp['yellow_usd_large'] ?? 40);
            $blueRate        = (float) ($planResp['blue_usd']         ?? 12.5);
            $greenRate       = (float) ($planResp['green_redeem_usd'] ?? 125);

            $yellowBal = (float) ($data['yellow_bal'] ?? 0);
            $blueBal   = (float) ($data['blue_bal']   ?? 0);
            $greenBal  = (float) ($data['green_bal']  ?? 0);
            $cashBal   = (float) ($data['cash_bal']   ?? 0);

            $yellowValueUsd = $yellowBal * ($yellowBal >= 3 ? $yellowLargeRate : $yellowSmallRate);
            $blueValueUsd   = $blueBal >= 4 ? $blueBal * $blueRate : 0;
            $greenValueUsd  = floor($greenBal / 6) * $greenRate;

            $cvLeft  = (float) ($data['total_cv_left'] ?? 0);
            $cvRight = (float) ($data['total_cv_right'] ?? 0);

            $strongLeg = 'Equal';
            if ($cvLeft > $cvRight) $strongLeg = 'Left';
            if ($cvRight > $cvLeft) $strongLeg = 'Right';

            // ----------  TDS rate decide karo ----------
            $user = auth()->user();
            $gstIn = null;
            $panVerified = false;
            $tdsRate = 0.20;
            $tdsSection = '194J';
            $isValidGst = false;

            if ($user) {
                $profile     = \App\Models\DistributorProfile::where('user_id', $user->id)->first();
                $gstIn       = $profile?->gst_in;
                $panVerified = (bool) ($profile?->pan_verified ?? false);

                $normalizedGst = strtoupper(trim((string) $gstIn));

                $isValidGst = !empty($normalizedGst)
                    && $normalizedGst !== 'URP'
                    && preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $normalizedGst);

                $tdsRate    = ($isValidGst && $panVerified) ? 0.02 : 0.20;
                $tdsSection = $isValidGst ? '194-O' : '194J';
            }

            $history = $this->getCommissionHistory($baId, 0, 100);

            // ----------  history me TDS fields add karo (sirf withdrawal par) ----------
            $history = array_map(function ($tx) use ($usdRate, $tdsRate, $tdsSection, $data) {
                $isWithdrawal = (($tx['category'] ?? '') === 'Withdrawal')
                    || (($tx['description'] ?? '') === 'wd_partner_payout');

                if ($isWithdrawal) {
                    $grossInr      = round(abs((float) ($tx['amount_usd'] ?? 0)) * $usdRate, 2);
                    $tdsAmountInr  = round($grossInr * $tdsRate, 2);
                    $netPayableInr = round($grossInr - $tdsAmountInr, 2);

                    $tx['tds_section']      = $tdsSection;
                    $tx['tds_rate_percent'] = round($tdsRate * 100, 2);
                    $tx['tds_amount_inr']   = $tdsAmountInr;
                    $tx['net_payable_inr']  = $netPayableInr;
                    $tx['status']           = ($data['allow_withdraw'] ?? true) ? 'Paid' : 'Held';
                }

                return $tx;
            }, $history);

            // Account-level commission is credited to the main BA, including TC payouts.
            $mainBaId = trim((string) ($data['main_ba_id'] ?? ''));
            if ($mainBaId === '') {
                $mainBaId = $baId;
            }
            $weeklyEarnings = $this->getWeeklyDashboardEarnings(
                $mainBaId, $year, $weekNo, $week, $usdRate
            );

            // Preserve existing history-derived green totals and all wallet fields.
            $unilevelGreenCoin = 0;
            foreach ($history as $tx) {
                if ($tx['point_type'] === 'green_bal') {
                    $unilevelGreenCoin += (float) $tx['amount_usd'];
                }
            }

            $unilevelGreenValueUsd = floor($unilevelGreenCoin / 6) * $greenRate;

            return [
                'member_id'         => $data['member_id'] ?? null,
                'ba_id'             => $data['ba_id'] ?? null,
                'rank_no'           => $data['rank_no'] ?? 0,
                'base_rank_no'      => $data['base_rank_no'] ?? 0,
                'eligible_rank_no'  => $data['eligible_rank_no'] ?? 0,

                // CV Volumes (counts, not money)
                'cv_left'           => $data['cv_left'] ?? '0.0000',
                'cv_right'          => $data['cv_right'] ?? '0.0000',
                'floating_cv_left'  => $data['floating_cv_left'] ?? '0.0000',
                'floating_cv_right' => $data['floating_cv_right'] ?? '0.0000',
                'total_cv_left'     => $data['total_cv_left'] ?? '0.0000',
                'total_cv_right'    => $data['total_cv_right'] ?? '0.0000',

                // Dashboard Widgets Data — now with INR everywhere
                'strong_leg'              => $strongLeg,

                'retail_profit_usd' => $weeklyEarnings['retail_profit_usd'],
                'retail_profit_inr' => $weeklyEarnings['retail_profit_inr'],

                'weekly_pairing_usd' => $weeklyEarnings['weekly_pairing_usd'],
                'weekly_pairing_inr' => $weeklyEarnings['weekly_pairing_inr'],
                'weekly_earnings' => $weeklyEarnings,

                'unilevel_green_coin'     => round($unilevelGreenCoin, 2),
                'unilevel_green_value_usd' => round($unilevelGreenValueUsd, 2),
                'unilevel_green_value_inr' => round($unilevelGreenValueUsd * $usdRate, 2),

                // Cash balance
                'cash_bal'          => $cashBal,
                'cash_bal_usd'      => round($cashBal, 4),
                'cash_bal_inr'      => round($cashBal * $usdRate, 2),

                // Coins (counts + USD value + INR value)
                'green_bal'         => $greenBal,
                'green_value_usd'   => round($greenValueUsd, 2),
                'green_value_inr'   => round($greenValueUsd * $usdRate, 2),
                'green_note' => $greenBal >= 6
                    ? floor($greenBal / 6) . " redemption(s) ready = \$" . number_format(floor($greenBal / 6) * $greenRate, 2)
                    : ($greenBal > 0
                        ? "Need " . (6 - (int) $greenBal) . " more Green Coins to redeem \$" . number_format($greenRate, 2)
                        : "Every 6 Green Coins = \$" . number_format($greenRate, 2)),
                'yellow_bal'        => $yellowBal,
                'yellow_value_usd'  => round($yellowValueUsd, 2),
                'yellow_value_inr'  => round($yellowValueUsd * $usdRate, 2),

                'blue_bal'          => $blueBal,
                'blue_value_usd'    => round($blueValueUsd, 2),
                'blue_value_inr'    => round($blueValueUsd * $usdRate, 2),

                'exchange_rate'     => $usdRate,
                'base_currency'     => 'USD',
                'display_currency'  => 'INR',

                'membership_status' => $data['membership_status'] ?? null,
                'total_steps'       => $data['total_steps'] ?? 0,
                'qualified_at'      => $data['qualified_at'] ?? null,
                'is_placed'         => $data['is_placed'] ?? !empty($data['binary_parent_id']),
                'placement_leg'     => $data['binary_side'] ?? null,
                'tc_bank_available' => (int) ($data['tc_bank_available'] ?? 0),
                'far_left_id'       => $data['far_left_id']       ?? null,
                'far_left_ba_id'    => $data['far_left_ba_id']    ?? null,
                'far_right_id'      => $data['far_right_id']      ?? null,
                'far_right_ba_id'   => $data['far_right_ba_id']   ?? null,

                // ----------  TDS summary ----------
                'tds_summary' => [
                    'gst_in'       => $gstIn,
                    'pan_verified' => $panVerified,
                    'section'      => $tdsSection,
                    'applied_rate' => round($tdsRate * 100, 2),
                    'reason'       => $isValidGst
                        ? ($panVerified ? 'Valid GSTIN + verified PAN' : 'Valid GSTIN but PAN not verified')
                        : 'GSTIN missing, invalid or URP',
                    'action_hint'  => $isValidGst
                        ? null
                        : 'Update your GSTIN to reduce TDS from 20% to 2%',
                ],

                'commission_breakdown' => [
                    'cash_count'   => collect($history)->where('point_type', 'cash_bal')->count(),
                    'yellow_count' => collect($history)->where('point_type', 'yellow_bal')->count(),
                    'green_count'  => collect($history)->where('point_type', 'green_bal')->count(),
                    'blue_count'   => collect($history)->where('point_type', 'blue_bal')->count(),
                    'other_count'  => collect($history)->whereNotIn('point_type', ['cash_bal', 'yellow_bal', 'green_bal', 'blue_bal'])->count(),
                ],

                'commissions_history' => $history,
            ];
        } catch (\Exception $e) {
            \Log::warning('Ignite memberDetails failed', [
                'ba_id' => $baId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Account-level booked cash earnings for the selected Ignite sales week.
     *
     * Pairing cash for every TC lands on the main account. pointTxs and pairings
     * report the same payout: never add the two. Legacy payouts may exist only
     * in the ledger. The dashboard uses positive cash commission posted inside
     * the selected sales-week interval, matching commission export. Scheduled
     * payout-day pairing and signed retail totals are preserved separately.
     * Null means unavailable, not a confirmed zero. All amounts here are gross
     * ledger credits, not the cash wallet balance or a net bank payout.
     */
    private function getWeeklyDashboardEarnings(
        string $mainBaId,
        int $year,
        ?int $weekNo,
        ?array $week,
        float $usdRate
    ): array {
        $result = $this->emptyWeeklyDashboardEarnings($year, $weekNo, 'calendar_unavailable');
        if (!$weekNo || !$week || empty($week['start']) || empty($week['end']) || empty($week['payout_date'])) {
            return $result;
        }

        try {
            $ist = new \DateTimeZone('Asia/Kolkata');
            $igniteTz = new \DateTimeZone('Asia/Singapore');
            $now = new \DateTimeImmutable('now', $ist);
            $start = new \DateTimeImmutable($week['start'], $ist);
            // getSalesCalendar returns the inclusive final second; use exclusive end.
            $end = (new \DateTimeImmutable($week['end'], $ist))->modify('+1 second');
            $payout = new \DateTimeImmutable($week['payout_date'], $ist);
            if ($end <= $start || $payout < $end) {
                throw new \RuntimeException('Invalid sales-week boundaries.');
            }
            $payoutDay = $payout->setTimezone($igniteTz)->format('Y-m-d');
            $result['start'] = $start->format('Y-m-d H:i:s');
            $result['end'] = $week['end'];
            $result['payout_date'] = $week['payout_date'];
            $result['calendar_is_settled'] = (bool) ($week['is_settled'] ?? false);
            if ($now < $start) {
                $result['status'] = $result['pairing_status'] = $result['retail_status'] = $result['scheduled_pairing_status'] = 'future_week';
                return $result;
            }

            $result['status'] = $result['pairing_status'] = $result['retail_status'] = $result['scheduled_pairing_status'] = 'api_unavailable';
            $afterId = 0;
            $retailUsd = 0.0;
            $pairingUsd = 0.0;
            $retailCount = 0;
            $pairingCount = 0;
            // Positive cash commission posted during the selected sales week.
            $weeklyCashUsd = 0.0;
            $weeklyCashInr = 0.0;
            $weeklyCashCount = 0;
            $cashBuckets = array_fill_keys(
                ['retail_profit', 'weekly_pairing', 'matching_bonus', 'other_cash_commission'],
                ['usd' => 0.0, 'inr' => 0.0, 'count' => 0]
            );
            $validRate = is_finite($usdRate) && $usdRate > 0;
            $complete = false;

            // The SDK sorts by ID, not transaction date. Scan all pages: imported
            // historical transactions can have higher IDs than newer dated rows.
            for ($page = 0; $page < 100; $page++) {
                $resp = $this->ignite->pointTxs($mainBaId, $afterId, 500);
                if (($resp['code'] ?? null) !== ResultCode::OK->value) {
                    throw new \RuntimeException('Ignite pointTxs code ' . ($resp['code'] ?? 'missing'));
                }
                $data = $resp['data'] ?? [];
                if (!is_array($data['rows'] ?? null) || !is_bool($data['has_more'] ?? null)) {
                    throw new \RuntimeException('Invalid Ignite pointTxs envelope.');
                }
                $lastId = $afterId;
                foreach ($data['rows'] as $tx) {
                    $id = (int) ($tx['id'] ?? 0);
                    if ($id <= $lastId) {
                        throw new \RuntimeException('Invalid or repeated Ignite transaction cursor.');
                    }
                    $lastId = $id;
                    if (($tx['point_type'] ?? null) !== 'cash_bal') continue;
                    $desc = (string) ($tx['description'] ?? '');
                    $isRetailOrPairing = in_array($desc, ['comm_retail', 'comm_pairing'], true);
                    $isCashCommission = ($tx['tx_type'] ?? null) === 'comm'
                        && !str_starts_with($desc, 'wd_');
                    if (!$isRetailOrPairing && !$isCashCommission) continue;

                    $amount = $tx['amount'] ?? null;
                    $created = $tx['created_at'] ?? null;
                    if (!is_string($created) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $created)
                        || !is_numeric($amount) || !is_finite((float) $amount)) {
                        throw new \RuntimeException('Invalid Ignite cash transaction.');
                    }
                    $postedAt = new \DateTimeImmutable($created, $igniteTz);
                    $parseErrors = \DateTimeImmutable::getLastErrors();
                    if ($parseErrors !== false && ($parseErrors['warning_count'] || $parseErrors['error_count'])) {
                        throw new \RuntimeException('Invalid Ignite cash transaction date.');
                    }

                    // Match commission-export: positive cash commission by transaction date.
                    // Exclude withdrawals, adjustments, coin redemptions and other weeks.
                    if ($isCashCommission && (float) $amount > 0
                        && $postedAt >= $start && $postedAt < $end) {
                        $weeklyCashUsd += (float) $amount;
                        if ($validRate) {
                            $weeklyCashInr += round((float) $amount * $usdRate, 2);
                        }
                        $weeklyCashCount++;

                        // Mutually exclusive breakdown of the same cash total.
                        $descLower = strtolower($desc);
                        $bucket = match (true) {
                            $desc === 'comm_retail' => 'retail_profit',
                            $desc === 'comm_pairing' => 'weekly_pairing',
                            str_contains($descLower, 'matching'),
                            str_contains($descLower, 'comm_match'),
                            str_contains($descLower, 'team_bonus') => 'matching_bonus',
                            default => 'other_cash_commission',
                        };
                        $cashBuckets[$bucket]['usd'] += (float) $amount;
                        if ($validRate) {
                            $cashBuckets[$bucket]['inr'] += round((float) $amount * $usdRate, 2);
                        }
                        $cashBuckets[$bucket]['count']++;
                    }

                    if ($desc === 'comm_retail' && $postedAt >= $start && $postedAt < $end) {
                        $retailUsd += (float) $amount;
                        $retailCount++;
                    } elseif ($desc === 'comm_pairing' && $postedAt->format('Y-m-d') === $payoutDay) {
                        $pairingUsd += (float) $amount;
                        $pairingCount++;
                    }
                }
                if (!$data['has_more']) {
                    $complete = true;
                    break;
                }
                if ($lastId <= $afterId) {
                    throw new \RuntimeException('Ignite pointTxs pagination did not advance.');
                }
                $afterId = $lastId;
            }
            if (!$complete) throw new \RuntimeException('Ignite pointTxs pagination limit reached.');

            $retailUsd = round($retailUsd, 4);
            $pairingUsd = round($pairingUsd, 4);
            $result['weekly_cash_usd'] = round($weeklyCashUsd, 4);
            $result['weekly_cash_inr'] = $validRate ? round($weeklyCashInr, 2) : null;
            $result['weekly_cash_transaction_count'] = $weeklyCashCount;
            // Preserve the previous signed/payout-day diagnostics, but display
            // posted commission for the selected week in the existing widgets.
            $result['retail_signed_usd'] = round($retailUsd, 2);
            $result['retail_signed_inr'] = $validRate ? round($retailUsd * $usdRate, 2) : null;
            $result['retail_signed_transaction_count'] = $retailCount;
            $result['scheduled_pairing_usd'] = round($pairingUsd, 2);
            $result['scheduled_pairing_inr'] = $validRate ? round($pairingUsd * $usdRate, 2) : null;
            $result['scheduled_pairing_transaction_count'] = $pairingCount;
            foreach ($cashBuckets as $bucket => $totals) {
                $result[$bucket . '_usd'] = round($totals['usd'], 4);
                $result[$bucket . '_inr'] = $validRate ? round($totals['inr'], 2) : null;
            }
            $result['retail_transaction_count'] = $cashBuckets['retail_profit']['count'];
            $result['pairing_transaction_count'] = $cashBuckets['weekly_pairing']['count'];
            $result['matching_bonus_transaction_count'] = $cashBuckets['matching_bonus']['count'];
            $result['other_cash_commission_transaction_count'] = $cashBuckets['other_cash_commission']['count'];
            $result['exchange_rate'] = $validRate ? $usdRate : null;
            $result['status'] = $validRate ? 'ok' : 'exchange_rate_unavailable';
            $result['retail_status'] = $now < $end ? 'current_to_date' : 'posted_in_sales_week';
            $result['scheduled_pairing_status'] = $pairingCount > 0 ? 'recorded_payout'
                : ($now < $payout ? 'pending_settlement'
                    : ($result['calendar_is_settled'] ? 'no_recorded_payout' : 'settlement_unconfirmed'));
            $result['pairing_status'] = $cashBuckets['weekly_pairing']['count'] > 0
                ? 'posted_in_sales_week'
                : ($now < $end ? 'current_to_date' : 'no_recorded_payout');
            // Keep the original Ignite flag visible rather than silently treating
            // the current week as settled when its scheduled payout is still ahead.
            $result['settlement_status'] = $now < $payout
                ? ($result['calendar_is_settled'] ? 'calendar_conflict' : 'pending_settlement')
                : ($result['calendar_is_settled'] ? 'settled' : 'settlement_unconfirmed');
            return $result;
        } catch (\Throwable $e) {
            Log::warning('Ignite weekly dashboard earnings unavailable', [
                'ba_id' => $mainBaId,
                'year' => $year,
                'week_no' => $weekNo,
                'error' => $e->getMessage(),
            ]);
            // Never return partial totals from a failed paginated fetch.
            $result['status'] = $result['pairing_status'] = $result['retail_status'] = $result['scheduled_pairing_status'] = 'api_unavailable';
            return $result;
        }
    }

    /**
     * Display-only TDS breakdown. Existing widget keys become net amounts.
     * The total cash balance is calculated separately from gross cash, never
     * from these net values. No transaction, wallet or payout is modified.
     */
    private function applyWeeklyEarningDeductions(array &$igniteData, float $tdsRate): void
    {
        $weekly = $igniteData['weekly_earnings'] ?? [];
        foreach (['retail_profit', 'weekly_pairing', 'matching_bonus', 'other_cash_commission'] as $prefix) {
            foreach (['usd' => 4, 'inr' => 2] as $currency => $precision) {
                $key = $prefix . '_' . $currency;
                $raw = $weekly[$key] ?? null;
                $gross = $tds = $net = null;
                if (is_numeric($raw) && is_finite((float) $raw)) {
                    $gross = round((float) $raw, $precision);
                    $tds = round(max(0, $gross) * $tdsRate, $precision);
                    $net = round($gross - $tds, $precision);
                }
                foreach (['gross' => $gross, 'tds' => $tds, 'net' => $net] as $type => $value) {
                    $breakdownKey = $prefix . '_' . $type . '_' . $currency;
                    $igniteData[$breakdownKey] = $value;
                    $weekly[$breakdownKey] = $value;
                }
                // No frontend key rename, including nested weekly earnings.
                $igniteData[$key] = $net;
                $weekly[$key] = $net;
            }
        }
        $weekly['tds_rate_percent'] = round($tdsRate * 100, 2);
        $weekly['commission_values_are_net'] = true;
        $weekly['tds_is_estimated'] = true;
        $igniteData['weekly_earnings'] = $weekly;
    }

    private function emptyWeeklyDashboardEarnings(int $year, ?int $weekNo, string $status): array
    {
        return [
            'year' => $year,
            'week_no' => $weekNo,
            'week_label' => $weekNo !== null ? sprintf('%d-W%02d', $year, $weekNo) : null,
            'start' => null,
            'end' => null,
            'payout_date' => null,
            'retail_profit_usd' => null,
            'retail_profit_inr' => null,
            'weekly_pairing_usd' => null,
            'weekly_pairing_inr' => null,
            'weekly_cash_usd' => null,
            'weekly_cash_inr' => null,
            'matching_bonus_usd' => null,
            'matching_bonus_inr' => null,
            'matching_bonus_transaction_count' => null,
            'other_cash_commission_usd' => null,
            'other_cash_commission_inr' => null,
            'other_cash_commission_transaction_count' => null,
            'retail_signed_usd' => null,
            'retail_signed_inr' => null,
            'retail_signed_transaction_count' => null,
            'scheduled_pairing_usd' => null,
            'scheduled_pairing_inr' => null,
            'scheduled_pairing_transaction_count' => null,
            'scheduled_pairing_status' => $status,
            'weekly_cash_transaction_count' => null,
            'retail_transaction_count' => null,
            'pairing_transaction_count' => null,
            'exchange_rate' => null,
            'source' => 'ignite_point_txs',
            'retail_scope' => 'cash_posted_in_sales_week',
            'pairing_scope' => 'cash_posted_in_sales_week',
            'scheduled_pairing_scope' => 'cash_posted_on_scheduled_payout_day_utc8',
            'cash_scope' => 'gross_positive_cash_commission_by_transaction_date',
            'calendar_is_settled' => null,
            'settlement_status' => null,
            'status' => $status,
            'retail_status' => $status,
            'pairing_status' => $status,
        ];
    }

    /**
     * Resolve the requested sales week or the actual current week in IST.
     * Use the calendar boundaries rather than a potentially cached is_current flag.
     */
    private function findWeeklyCvPeriod(?array $calendar, ?int $weekNo = null): ?array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata'));
        foreach ($calendar['all_months'] ?? [] as $month) {
            foreach ($month['weeks'] ?? [] as $week) {
                if ($weekNo !== null) {
                    if ((int) ($week['week_no'] ?? 0) === $weekNo) {
                        return $week;
                    }
                    continue;
                }
                if (empty($week['start']) || empty($week['end'])) continue;
                $start = new \DateTimeImmutable($week['start'], $now->getTimezone());
                $end = new \DateTimeImmutable($week['end'], $now->getTimezone());
                if ($now >= $start && $now < $end->modify('+1 second')) {
                    return $week;
                }
            }
        }
        return null;
    }

    /**
     * Read all outstanding network CV transactions once and group by ORIGINAL sales week.
     * Signed amounts include refunds and placement adjustments. Do not group by settlement week.
     * Null means the read was unsuccessful/incomplete, never a confirmed zero balance.
     */
    private function getFloatingCvBySalesWeek(string $baId): ?array
    {
        try {
            $afterId = 0;
            $buckets = [];
            for ($page = 0; $page < 100; $page++) {
                $response = $this->ignite->floatingCvTxs($baId, $afterId, 500);
                if (($response['code'] ?? null) !== ResultCode::OK->value) {
                    throw new \RuntimeException('Ignite floating CV API returned code ' . ($response['code'] ?? 'missing'));
                }
                $data = $response['data'] ?? [];
                if (!is_array($data['rows'] ?? null) || !is_bool($data['has_more'] ?? null)) {
                    throw new \RuntimeException('Invalid floating CV response.');
                }
                $lastId = $afterId;
                foreach ($data['rows'] as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    $year = (int) ($row['sales_week']['year'] ?? 0);
                    $week = (int) ($row['sales_week']['week_no'] ?? 0);
                    $side = (int) ($row['side'] ?? 0);
                    $amount = $row['amount'] ?? null;
                    if ($id <= $lastId || $year < 1 || $week < 1 || $week > 53
                        || !in_array($side, [1, 2], true) || !is_numeric($amount)
                        || !is_finite((float) $amount)) {
                        throw new \RuntimeException('Invalid floating CV transaction or cursor.');
                    }
                    $lastId = $id;
                    $key = sprintf('%d-W%02d', $year, $week);
                    $buckets[$key] ??= ['left_cv' => 0.0, 'right_cv' => 0.0, 'transaction_count' => 0];
                    $field = $side === 1 ? 'left_cv' : 'right_cv';
                    $buckets[$key][$field] += (float) $amount;
                    $buckets[$key]['transaction_count']++;
                }
                if (!$data['has_more']) return $buckets;
                if ($lastId <= $afterId) {
                    throw new \RuntimeException('Floating CV pagination did not advance.');
                }
                $afterId = $lastId;
            }
            throw new \RuntimeException('Floating CV pagination safety limit reached.');
        } catch (\Throwable $e) {
            Log::warning('Ignite weekly CV fetch failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Report only what the SDK can establish. Historical rows may already have settled.
     * Do not present absent historical floating rows as zero historical CV earned.
     */
    private function buildWeeklyCvResult(int $year, ?int $weekNo, ?array $week, ?array $buckets): array
    {
        $result = [
            'year' => $year,
            'week_no' => $weekNo,
            'week_label' => $weekNo !== null ? sprintf('%d-W%02d', $year, $weekNo) : null,
            'left_cv' => null,
            'right_cv' => null,
            'total_cv' => null,
            'transaction_count' => null,
            'source' => 'ignite_floating_cv_txs',
            'scope' => 'pending_network_cv_by_sales_week',
            'status' => 'calendar_unavailable',
        ];
        if (!$week || !$weekNo || empty($week['start']) || empty($week['end'])) return $result;

        $tz = new \DateTimeZone('Asia/Kolkata');
        $now = new \DateTimeImmutable('now', $tz);
        $start = new \DateTimeImmutable($week['start'], $tz);
        $end = new \DateTimeImmutable($week['end'], $tz);
        if ($now < $start) {
            $result['status'] = 'future_week';
            return $result;
        }
        if ($buckets === null) {
            $result['status'] = 'api_unavailable';
            return $result;
        }
        $bucket = $buckets[$result['week_label']] ?? null;
        $isCurrent = $now < $end->modify('+1 second');
        if (!$isCurrent && $bucket === null) {
            $result['status'] = 'historical_unavailable';
            $result['transaction_count'] = 0; // no pending rows; historical total is unknown
            return $result;
        }
        $result['left_cv'] = round((float) ($bucket['left_cv'] ?? 0), 4);
        $result['right_cv'] = round((float) ($bucket['right_cv'] ?? 0), 4);
        $result['total_cv'] = round($result['left_cv'] + $result['right_cv'], 4);
        $result['transaction_count'] = (int) ($bucket['transaction_count'] ?? 0);
        $result['status'] = $isCurrent ? 'current_pending' : 'historical_pending_only';
        return $result;
    }

    /**
     * Fetch the member's commission history (Ledger) from Ignite.
     * Every row now carries USD + INR + a display string.
     */
    private function getCommissionHistory(string $baId, int $afterId = 0, int $limit = 50): array
    {
        try {
            $response = $this->ignite->pointTxs($baId, $afterId, $limit);

            if (($response['code'] ?? null) !== ResultCode::OK->value) {
                return [];
            }

            $usdRate = (float) \App\Models\Setting::where('group', 'exchange_rate')
                ->where('key', 'usd_to_inr')
                ->value('value') ?: 0;

            $rows = $response['data']['rows'] ?? [];

            return array_map(function ($row) use ($usdRate) {
                $category = match ($row['tx_type']) {
                    'comm'  => 'Commission',
                    'cr'    => 'RedeemCoin',
                    'wd'    => 'Withdrawal',
                    'adj'   => 'Adjustment',
                    'pv'    => 'CV',
                    default => ucfirst($row['tx_type'] ?? 'Other'),
                };

                $amount      = (float) ($row['amount'] ?? 0);
                $pointType   = $row['point_type'] ?? '';
                $isCashRow   = $pointType === 'cash_bal';
                $isCoinRow   = in_array($pointType, ['green_bal', 'yellow_bal', 'blue_bal'], true);
                $isCvRow     = in_array($pointType, ['pv1_bal', 'pv2_bal'], true);

                // INR only for cash (money). Coin rows are counts, CV rows are counts.
                $amountInr = $isCashRow ? round($amount * $usdRate, 2) : null;

                // Display string — currency-correct
                if ($isCashRow) {
                    $sign = $amount < 0 ? '-' : ($amount > 0 ? '+' : '');
                    $amountDisplay = $sign . '₹' . number_format(abs($amount * $usdRate), 2);
                } elseif ($isCoinRow) {
                    $unit = match ($pointType) {
                        'green_bal'  => 'GC',
                        'yellow_bal' => 'YC',
                        'blue_bal'   => 'BC',
                        default      => '',
                    };
                    $sign = $amount < 0 ? '-' : ($amount > 0 ? '+' : '');
                    $amountDisplay = $sign . number_format(abs($amount), 2) . ' ' . $unit;
                } elseif ($isCvRow) {
                    $sign = $amount < 0 ? '-' : ($amount > 0 ? '+' : '');
                    $amountDisplay = $sign . number_format(abs($amount), 2) . ' CV';
                } else {
                    $sign = $amount < 0 ? '-' : ($amount > 0 ? '+' : '');
                    $amountDisplay = $sign . number_format(abs($amount), 2);
                }

                $dateCreated = $row['created_at'] ? \Carbon\Carbon::parse($row['created_at'])->format('d/m/Y') : '-';

                return [
                    'id'            => $row['id'],
                    'category'      => $category,
                    'point_type'    => $pointType,
                    'date_created'  => $dateCreated,
                    'date_release'  => $dateCreated,
                    'description'   => $row['description'] ?? '-',

                    // Raw amounts (both currencies — null where not applicable)
                    'amount_usd'    => $amount,
                    'amount_inr'    => $amountInr,

                    // Ready-to-render string
                    'amount'        => $amountDisplay,

                    'related_orderid' => $row['order_no'] ?: 'N/A',
                    'related_member' => $row['rel_ba_id'] ?? $row['rel_member_id'] ?? 'N/A',
                ];
            }, $rows);
        } catch (\Exception $e) {
            \Log::warning('Ignite pointTxs failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * API Endpoint for infinite scroll / pagination on the Commissions History table.
     */
    public function commissionHistory(Request $request)
    {
        $user = $request->user();

        if (!$user || empty($user->distributor_id)) {
            return response()->json(['success' => false, 'message' => 'Not registered on Ignite'], 422);
        }

        $afterId = (int) $request->input('after_id', 0);
        $limit   = min(max((int) $request->input('limit', 50), 1), 500);

        $history = $this->getCommissionHistory($user->distributor_id, $afterId, $limit);

        try {
            $rawResponse = $this->ignite->pointTxs($user->distributor_id, $afterId, $limit);
            $hasMore = $rawResponse['data']['has_more'] ?? false;
        } catch (\Throwable $e) {
            $hasMore = false;
        }

        $usdRate = (float) \App\Models\Setting::where('group', 'exchange_rate')
            ->where('key', 'usd_to_inr')
            ->value('value') ?: 0;

        return response()->json([
            'success'  => true,
            'currency' => ['base' => 'USD', 'display' => 'INR', 'exchange_rate' => $usdRate],
            'data'     => $history,
            'has_more' => $hasMore,
        ]);
    }

    /**
     * Get sales calendar for one year, cached for 6 hours.
     */

    // private function getSalesCalendar(int $year): ?array
    // {
    //     try {
    //         $resp = Cache::remember("ignite_sales_calendar_{$year}", 21600, function () use ($year) {
    //             return $this->ignite->salesCalendar($year);
    //         });

    //         if (($resp['code'] ?? null) !== ResultCode::OK->value) {
    //             return null;
    //         }

    //         $data = $resp['data'] ?? [];

    //         $utc8 = new \DateTimeZone('Asia/Singapore');
    //         $ist  = new \DateTimeZone('Asia/Kolkata');

    //         $toIst = function (?string $date, string $time = '00:00:00') use ($utc8, $ist): ?string {
    //             if (!$date) return null;
    //             $dt = new \DateTime("{$date} {$time}", $utc8);
    //             $dt->setTimezone($ist);
    //             return $dt->format('Y-m-d H:i:s');
    //         };

    //         $allMonths = [];

    //         foreach (($data['months'] ?? []) as $month) {
    //             $weeksData = [];
    //             foreach (($month['weeks'] ?? []) as $week) {
    //                 $endDateTime = $week['end_date'] ? (new \DateTime("{$week['end_date']} 00:00:00", $utc8))->modify('+1 day') : null;

    //                 $weeksData[] = [
    //                     'week_no'    => $week['week_no'] ?? null,
    //                     'start'      => $toIst($week['start_date'] ?? null, '00:00:00'),
    //                     'end'        => $toIst($week['end_date'] ?? null, '23:59:59'),
    //                     'payout_date' => $endDateTime ? $toIst($endDateTime->format('Y-m-d'), '00:00:00') : null,
    //                     'is_current' => (bool) ($week['is_current'] ?? false),
    //                     'is_settled' => (bool) ($week['is_settled'] ?? false),
    //                 ];
    //             }

    //             $allMonths[] = [
    //                 'month_no'   => $month['month_no'] ?? null,
    //                 'label'      => $month['label'] ?? null,
    //                 'is_current' => (bool) ($month['is_current'] ?? false),
    //                 'weeks'      => $weeksData,
    //             ];
    //         }

    //         return [
    //             'year'       => $data['year'] ?? $year,
    //             'all_months' => $allMonths,
    //         ];
    //     } catch (\Throwable $e) {
    //         Log::warning('Ignite salesCalendar failed', ['year' => $year, 'error' => $e->getMessage()]);
    //         return null;
    //     }
    // }


    private function getSalesCalendar(int $year): ?array
    {
        try {
            $resp = Cache::remember("ignite_sales_calendar_v2_{$year}", 21600, function () use ($year) {
                return $this->ignite->salesCalendar($year);
            });

            if (($resp['code'] ?? null) !== ResultCode::OK->value) {
                return null;
            }

            $data = $resp['data'] ?? [];

            $utc8 = new \DateTimeZone('Asia/Singapore');
            $ist  = new \DateTimeZone('Asia/Kolkata');

            // Convert Ignite UTC+8 datetime into IST.
            $toIst = function (?string $dateTime) use ($utc8, $ist): ?\DateTimeImmutable {
                if (empty($dateTime)) {
                    return null;
                }

                $dt = new \DateTimeImmutable($dateTime, $utc8);

                return $dt->setTimezone($ist);
            };

            $allMonths = [];

            foreach (($data['months'] ?? []) as $month) {
                $weeksData = [];

                foreach (($month['weeks'] ?? []) as $week) {

                    // Ignite provides actual weekly boundaries in UTC+8.
                    $startAt = $toIst($week['start_at'] ?? null);
                    $endAt   = $toIst($week['end_at'] ?? null);

                    // end_at is exclusive, so subtract one second.
                    $end = $endAt
                        ? $endAt->modify('-1 second')
                        : null;

                    // Saturday settlement at 07:30 AM IST.
                    $payout = $endAt
                        ? $endAt->modify('+8 hours')
                        : null;

                    $weeksData[] = [
                        'week_no'     => $week['week_no'] ?? null,
                        'start'       => $startAt?->format('Y-m-d H:i:s'),
                        'end'         => $end?->format('Y-m-d H:i:s'),
                        'payout_date' => $payout?->format('Y-m-d H:i:s'),
                        'is_current'  => (bool) ($week['is_current'] ?? false),
                        'is_settled'  => (bool) ($week['is_settled'] ?? false),
                    ];
                }

                $allMonths[] = [
                    'month_no'   => $month['month_no'] ?? null,
                    'label'      => $month['label'] ?? null,
                    'is_current' => (bool) ($month['is_current'] ?? false),
                    'weeks'      => $weeksData,
                ];
            }

            return [
                'year'       => $data['year'] ?? $year,
                'all_months' => $allMonths,
            ];
        } catch (\Throwable $e) {
            Log::warning('Ignite salesCalendar failed', [
                'year'  => $year,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Calculate general user statistics.
     */
    private function getUserStats($userId)
    {
        $totalOrders = Order::where('user_id', $userId)->count();
        $wishlistCount = Wishlist::where('user_id', $userId)->count();

        $totalPoints = Order::where('user_id', $userId)
            ->where('status', 'confirmed')
            ->sum('commissionable_volume') ?? 0;

        $reviewsCount  = ProductReview::where('user_id', $userId)->count();
        $averageRating = ProductReview::where('user_id', $userId)->avg('rating');

        $cart = Cart::where('user_id', $userId)->latest()->first();
        $cartItemsCount = 0;
        $cartTotal = 0;
        if ($cart) {
            $cartItems = DB::table('cart_items')->where('cart_id', $cart->id)->get();
            $cartItemsCount = $cartItems->count();
            foreach ($cartItems as $item) {
                $cartTotal += $item->unit_price * $item->quantity;
            }
        }

        return [
            'total_orders'   => $totalOrders,
            'wishlist'       => $wishlistCount,
            'points_earned'  => number_format((float) $totalPoints, 2, '.', ''),
            'points_unit'    => 'CV',   // CV, not USD
            'reviews'        => $reviewsCount,
            'average_rating' => $averageRating ? round($averageRating, 1) : 0,
            'cart_items'     => $cartItemsCount,
        ];
    }

    /**
     * Get the user's most recent order with product details.
     */
    private function getLatestOrder($userId)
    {
        $order = Order::with(['lines.product.images'])
            ->where('user_id', $userId)
            ->latest('created_at')
            ->first();

        if (!$order) {
            return null;
        }

        $orderItems = [];
        foreach ($order->lines as $line) {
            $product = $line->product;
            if ($product) {
                $images = $product->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_url' => asset('storage/' . $image->image),
                        'is_primary' => $image->is_primary
                    ];
                });

                $orderItems[] = [
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                    'name' => $product->name,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unit_price,
                    'line_total' => $line->line_total,
                    'images' => $images
                ];
            }
        }

        return [
            'order_reference' => $order->order_reference,
            'order_date' => $order->created_at->format('M d, Y'),
            'status' => $order->status,
            'currency' => 'INR',   // local order paid in INR
            'total_payable' => $order->total_payable,
            'courier_company' => $order->courier_company,
            'courier_tracking_number' => $order->courier_tracking_number,
            'courier_status' => $order->courier_status,
            'courier_delivery_date' => $order->courier_delivery_date,
            'expected_delivery' => $order->courier_delivery_date
                ? date('M d', strtotime($order->courier_delivery_date))
                : null,
            'items' => $orderItems,
            'sales_week' => $order->sales_week_year && $order->sales_week_no
                ? "{$order->sales_week_year}-W" . str_pad($order->sales_week_no, 2, '0', STR_PAD_LEFT)
                : null,
            'settlement_week' => $order->settlement_week_year && $order->settlement_week_no
                ? "{$order->settlement_week_year}-W" . str_pad($order->settlement_week_no, 2, '0', STR_PAD_LEFT)
                : null,
            'cv' => number_format((float) ($order->commissionable_volume ?? 0), 2, '.', ''),
            'cv_unit' => 'CV',
        ];
    }

    /**
     * Get recent activity for the user (orders, reviews, wishlist, cart).
     */
    private function getRecentActivity($userId)
    {
        $activities = [];

        $orders = Order::where('user_id', $userId)
            ->latest('created_at')
            ->limit(10)
            ->get();

        foreach ($orders as $order) {
            $orderLine = OrderLine::where('order_id', $order->id)->first();
            $productName = $orderLine
                ? (Product::find($orderLine->product_id)?->name ?? 'Product')
                : 'Product';

            $cv = (float) ($order->commissionable_volume ?? 0);

            $activities[] = [
                'type'              => 'order',
                'event'             => "Product Purchase: {$productName}",
                'created_at'        => $order->created_at->format('M d, Y H:i:s'),
                'updated_at'        => $order->updated_at->format('M d, Y H:i:s'),
                'created_timestamp' => $order->created_at->timestamp,
                'updated_timestamp' => $order->updated_at->timestamp,
                'points_earned'     => '+' . number_format($cv, 2, '.', '') . ' CV',
                'points_unit'       => 'CV',
                'status'            => 'Confirmed',
                'order_reference'   => $order->order_reference,
                'sales_week' => $order->sales_week_year && $order->sales_week_no
                    ? "{$order->sales_week_year}-W" . str_pad($order->sales_week_no, 2, '0', STR_PAD_LEFT)
                    : null,
                'settlement_week' => $order->settlement_week_year && $order->settlement_week_no
                    ? "{$order->settlement_week_year}-W" . str_pad($order->settlement_week_no, 2, '0', STR_PAD_LEFT)
                    : null,
            ];
        }

        $recentReviews = ProductReview::where('user_id', $userId)
            ->with('product')
            ->latest('created_at')
            ->limit(5)
            ->get();

        foreach ($recentReviews as $review) {
            $productName = $review->product?->name ?? 'Product';
            $activities[] = [
                'type' => 'review',
                'event' => "Product Review: {$productName}",
                'created_at' => $review->created_at->format('M d, Y H:i:s'),
                'updated_at' => $review->updated_at->format('M d, Y H:i:s'),
                'created_timestamp' => $review->created_at->timestamp,
                'updated_timestamp' => $review->updated_at->timestamp,
                'rating' => $review->rating,
                'review_text' => $review->review_text,
                'status' => $review->status ?? 'active',
                'product_id' => $review->product_id
            ];
        }

        $wishlistItems = Wishlist::where('user_id', $userId)
            ->with('product')
            ->latest('created_at')
            ->limit(10)
            ->get();

        foreach ($wishlistItems as $wishlist) {
            $productName = $wishlist->product?->name ?? 'Product';
            $activities[] = [
                'type' => 'wishlist',
                'event' => "Added to Wishlist: {$productName}",
                'created_at' => $wishlist->created_at->format('M d, Y H:i:s'),
                'updated_at' => $wishlist->updated_at->format('M d, Y H:i:s'),
                'created_timestamp' => $wishlist->created_at->timestamp,
                'updated_timestamp' => $wishlist->updated_at->timestamp,
                'product_id' => $wishlist->product_id,
                'wishlist_id' => $wishlist->id
            ];
        }

        $carts = Cart::where('user_id', $userId)
            ->with('items.product')
            ->latest('created_at')
            ->limit(10)
            ->get();

        foreach ($carts as $cart) {
            $cartItems = DB::table('cart_items')
                ->where('cart_id', $cart->id)
                ->join('products', 'cart_items.product_id', '=', 'products.id')
                ->select('products.name', 'cart_items.quantity', 'cart_items.created_at', 'cart_items.updated_at')
                ->get();

            foreach ($cartItems as $item) {
                $createdAt = $item->created_at
                    ? date('M d, Y H:i:s', strtotime($item->created_at))
                    : $cart->created_at->format('M d, Y H:i:s');
                $updatedAt = $item->updated_at
                    ? date('M d, Y H:i:s', strtotime($item->updated_at))
                    : $cart->updated_at->format('M d, Y H:i:s');
                $createdTimestamp = $item->created_at ? strtotime($item->created_at) : $cart->created_at->timestamp;
                $updatedTimestamp = $item->updated_at ? strtotime($item->updated_at) : $cart->updated_at->timestamp;

                $activities[] = [
                    'type' => 'cart',
                    'event' => "Added to Cart: {$item->name} (Qty: {$item->quantity})",
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                    'created_timestamp' => $createdTimestamp,
                    'updated_timestamp' => $updatedTimestamp,
                    'quantity' => $item->quantity,
                    'product_name' => $item->name
                ];
            }
        }

        usort($activities, function ($a, $b) {
            return $b['created_timestamp'] - $a['created_timestamp'];
        });

        return array_slice($activities, 0, 10);
    }

    /**
     * Get wishlist items with product details.
     */
    private function getWishlistItems($userId)
    {
        $wishlistItems = Wishlist::where('user_id', $userId)
            ->with(['product.images' => function ($query) {
                $query->orderBy('is_primary', 'desc')->orderBy('sort_order');
            }])
            ->latest()
            ->get();

        $items = [];
        foreach ($wishlistItems as $wishlist) {
            $product = $wishlist->product;
            if ($product) {
                $items[] = [
                    'id' => $wishlist->id,
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'retail_price' => $product->retail_price,
                    'distributor_price' => $product->distributor_price,
                    'currency' => 'INR',
                    'images' => $product->images->map(function ($image) {
                        return [
                            'id' => $image->id,
                            'image_url' => asset('storage/' . $image->image),
                            'is_primary' => $image->is_primary
                        ];
                    }),
                    'added_at' => $wishlist->created_at->format('M d, Y')
                ];
            }
        }
        return $items;
    }

    /**
     * Get cart items with product details.
     */
    private function getCartItems($userId)
    {
        $cart = Cart::where('user_id', $userId)->latest()->first();
        if (!$cart) {
            return [];
        }

        $cartItems = DB::table('cart_items')->where('cart_id', $cart->id)->get();
        $items = [];

        foreach ($cartItems as $cartItem) {
            $product = Product::with(['images' => function ($query) {
                $query->orderBy('is_primary', 'desc')->orderBy('sort_order');
            }])->find($cartItem->product_id);

            if ($product) {
                $items[] = [
                    'id' => $cartItem->id,
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'quantity' => $cartItem->quantity,
                    'unit_price' => number_format(
                        (float) ($cartItem->unit_price > 0 ? $cartItem->unit_price : $product->distributor_price),
                        2,
                        '.',
                        ''
                    ),
                    'line_total' => number_format(
                        (float) ($cartItem->unit_price > 0 ? $cartItem->unit_price : $product->distributor_price) * $cartItem->quantity,
                        2,
                        '.',
                        ''
                    ),
                    'currency' => 'INR',
                    'images' => $product->images->map(function ($image) {
                        return [
                            'id' => $image->id,
                            'image_url' => asset('storage/' . $image->image),
                            'is_primary' => $image->is_primary
                        ];
                    })
                ];
            }
        }
        return $items;
    }

    /**
     * Get global marketplace statistics (public).
     */
    public function getStats()
    {
        try {
            $reviews = ProductReview::query()
                ->select([
                    'product_reviews.id',
                    'product_reviews.rating',
                    'product_reviews.review_text',
                    'product_reviews.created_at',
                    'users.id as user_id',
                    'users.full_name',
                    'users.profile_picture',
                    'addresses.state',
                ])
                ->join('users', 'users.id', '=', 'product_reviews.user_id')
                ->leftJoin('addresses', function ($join) {
                    $join->on('addresses.user_id', '=', 'users.id');
                })
                ->orderByDesc('product_reviews.created_at')
                ->get()
                ->map(function ($review) {
                    return [
                        'id' => $review->id,
                        'rating' => $review->rating,
                        'review_text' => $review->review_text,
                        'created_at' => $review->created_at
                            ? $review->created_at->format('Y-m-d H:i:s')
                            : null,
                        'user' => [
                            'id' => $review->user_id,
                            'full_name' => $review->full_name,
                            'profile_picture' => $review->profile_picture
                                ? asset('storage/' . $review->profile_picture)
                                : null,
                            'state' => $review->state ?? 'Not Provided',
                        ],
                    ];
                });

            $totalReviews = ProductReview::count();
            $averageRating = ProductReview::avg('rating');

            $totalBuyers = DB::table('orders')
                ->whereNull('deleted_at')
                ->whereNotNull('user_id')
                ->distinct()
                ->count('user_id');

            $repeatBuyers = DB::table('orders')
                ->whereNull('deleted_at')
                ->whereNotNull('user_id')
                ->select('user_id')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > 1')
                ->get()
                ->count();

            $repeatBuyerPercentage = $totalBuyers > 0
                ? round(($repeatBuyers / $totalBuyers) * 100)
                : 0;

            $totalCities = DB::table('addresses')
                ->whereNull('deleted_at')
                ->whereNotNull('city')
                ->where('city', '!=', '')
                ->distinct()
                ->count('city');

            return response()->json([
                'success' => true,
                'data' => [
                    'statistics' => [
                        'total_reviews' => $totalReviews,
                        'average_rating' => round((float) $averageRating, 1),
                        'repeat_buyers_percentage' => $repeatBuyerPercentage,
                        'total_cities' => $totalCities,
                    ],
                    'reviews' => $reviews,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get distributor-specific statistics including Ignite rank progress.
     */
    /**
     * Get distributor-specific statistics including Ignite rank progress.
     *
     * This method retrieves local order statistics and combines them with
     * Ignite's rank progress data. It also calculates pre-formatted fields
     * (like current rank name, next rank name, and total CV from Ignite)
     * so the frontend can directly consume them without complex mapping.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */

    // public function getDistributorStats(Request $request)
    // {
    //     try {
    //         $authUser = Auth::user();

    //         if (!$authUser) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Unauthenticated. Please login first.',
    //                 'data'    => [],
    //             ], 401);
    //         }

    //         if ($authUser->account_type !== 'distributor') {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Access denied. Only distributors can access this data.',
    //                 'data'    => [],
    //             ], 403);
    //         }

    //         $userId = $authUser->id;

    //         $user = User::where('account_type', 'distributor')
    //             ->where('id', $userId)
    //             ->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Distributor not found',
    //                 'data'    => [],
    //             ], 404);
    //         }

    //         // Clean distributor_id for response (strip "-001" style suffix)
    //         $cleanDistributorId = null;
    //         if (!empty($user->distributor_id)) {
    //             $cleanDistributorId = preg_replace('/-\d+$/', '', $user->distributor_id);
    //         }

    //         // ---------------------------------------------------------------
    //         // Local order stats
    //         // ---------------------------------------------------------------
    //         $stats = DB::table('orders as o')
    //             ->join('order_lines as ol', 'o.id', '=', 'ol.order_id')
    //             ->join('products as p', 'ol.product_id', '=', 'p.id')
    //             ->where('o.user_id', $userId)
    //             ->where('o.status', '!=', 'cancelled')
    //             ->select([
    //                 DB::raw('COUNT(DISTINCT o.id) as total_orders'),
    //                 DB::raw('COALESCE(SUM(COALESCE(p.distributor_mrp, 0) * ol.quantity), 0) as total_amount_mrp'),
    //                 DB::raw('COALESCE(SUM((COALESCE(p.distributor_mrp, 0) - COALESCE(p.distributor_price, 0)) * ol.quantity), 0) as total_savings'),
    //             ])
    //             ->first();

    //         // ---------------------------------------------------------------
    //         // Ignite: rank progress, CV, coins redeemed
    //         // ---------------------------------------------------------------
    //         $rankProgress           = null;
    //         $totalCoinsRedeemed     = 0;
    //         $igniteCv               = 0;
    //         $currentRankName        = 'Unranked';
    //         $nextRankName           = 'N/A';
    //         $rankProgressPercentage = 0;
    //         $blockingConditions     = [];

    //         if ($user->distributor_id) {
    //             $baId = $user->distributor_id;

    //             // 1. Rank progress
    //             try {
    //                 $response = $this->ignite->rankProgress($baId);

    //                 if (($response['code'] ?? null) === ResultCode::OK->value) {
    //                     $rankProgress  = $response['data'] ?? [];
    //                     $ranks         = $rankProgress['ranks'] ?? [];
    //                     $currentRankNo = (int) ($rankProgress['current']['rank_no'] ?? 0);

    //                     foreach ($ranks as $rank) {
    //                         if ((int) ($rank['rank_no'] ?? 0) === $currentRankNo) {
    //                             $currentRankName = $rank['name'] ?? $currentRankName;
    //                             break;
    //                         }
    //                     }

    //                     foreach ($ranks as $rank) {
    //                         if (isset($rank['conditions']['direct_cv']['current'])) {
    //                             $igniteCv = (float) $rank['conditions']['direct_cv']['current'];
    //                             break;
    //                         }
    //                     }

    //                     $sorted = $ranks;
    //                     usort($sorted, fn($a, $b) => (int)($a['rank_no'] ?? 0) <=> (int)($b['rank_no'] ?? 0));

    //                     $nextRankData = null;
    //                     foreach ($sorted as $rank) {
    //                         if ((int) ($rank['rank_no'] ?? 0) > $currentRankNo) {
    //                             $nextRankData = $rank;
    //                             break;
    //                         }
    //                     }

    //                     if ($nextRankData !== null) {
    //                         $nextRankName = $nextRankData['name'] ?? 'N/A';

    //                         $metCount   = 0;
    //                         $totalCount = 0;

    //                         $conditionLabels = [
    //                             'steps'               => 'Pairing Steps',
    //                             'direct_cv'           => 'Direct CV',
    //                             'downlines_one_below' => 'Downlines (1 below)',
    //                             'downlines_two_below' => 'Downlines (2 below)',
    //                             'tenure'              => 'Tenure (months)',
    //                         ];

    //                         foreach ($conditionLabels as $key => $label) {
    //                             if (!isset($nextRankData['conditions'][$key])) {
    //                                 continue;
    //                             }

    //                             $totalCount++;
    //                             $cond = $nextRankData['conditions'][$key];

    //                             if (!empty($cond['met'])) {
    //                                 $metCount++;
    //                             } else {
    //                                 $blockingConditions[] = [
    //                                     'key'      => $key,
    //                                     'label'    => $label,
    //                                     'current'  => $cond['current']  ?? 0,
    //                                     'required' => $cond['required'] ?? 0,
    //                                 ];
    //                             }
    //                         }

    //                         $rankProgressPercentage = $totalCount > 0
    //                             ? (int) round(($metCount / $totalCount) * 100)
    //                             : 0;
    //                     } else {
    //                         $nextRankName = 'Max Rank Achieved';
    //                         $rankProgressPercentage = 100;
    //                     }
    //                 }
    //             } catch (\Throwable $e) {
    //                 Log::warning('Ignite rankProgress failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
    //             }

    //             // 2. Coins redeemed (paginated)
    //             try {
    //                 $afterId = 0;
    //                 $guard   = 0;

    //                 do {
    //                     $txResp = $this->ignite->pointTxs($baId, $afterId, 500);
    //                     $rows   = $txResp['data']['rows'] ?? [];

    //                     foreach ($rows as $tx) {
    //                         $txType    = $tx['tx_type']    ?? null;
    //                         $pointType = $tx['point_type'] ?? null;

    //                         if ($txType === 'cr' && in_array($pointType, ['yellow_bal', 'blue_bal', 'green_bal'], true)) {
    //                             $totalCoinsRedeemed += abs((float) ($tx['amount'] ?? 0));
    //                         }
    //                     }

    //                     if (empty($rows) || !($txResp['data']['has_more'] ?? false)) {
    //                         break;
    //                     }

    //                     $afterId = (int) end($rows)['id'];
    //                     $guard++;
    //                 } while ($guard < 100);
    //             } catch (\Throwable $e) {
    //                 Log::warning('Ignite pointTxs failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
    //             }
    //         }

    //         // ---------------------------------------------------------------
    //         // Sales Period + Calendar History (with actual sales data)
    //         // ---------------------------------------------------------------
    //         $salesPeriod          = null;
    //         $salesCalendarHistory = [];

    //         try {
    //             $currentYear = (int) now()->year;
    //             $calendar    = $this->getSalesCalendar($currentYear);

    //             // Year boundary fallback
    //             if (!$calendar || !$this->calendarHasCurrentWeek($calendar)) {
    //                 $prevCalendar = $this->getSalesCalendar($currentYear - 1);
    //                 if ($prevCalendar && $this->calendarHasCurrentWeek($prevCalendar)) {
    //                     $calendar = $prevCalendar;
    //                 }
    //             }

    //             if ($calendar) {
    //                 // Flatten weeks
    //                 $allWeeks = [];
    //                 foreach (($calendar['all_months'] ?? []) as $month) {
    //                     foreach (($month['weeks'] ?? []) as $w) {
    //                         $allWeeks[] = $w;
    //                     }
    //                 }

    //                 usort($allWeeks, fn($a, $b) => strcmp($a['start'] ?? '', $b['start'] ?? ''));

    //                 // Find current week
    //                 $now         = \Carbon\Carbon::now('Asia/Kolkata');
    //                 $currentWeek = null;

    //                 foreach ($allWeeks as $w) {
    //                     if (!empty($w['is_current'])) {
    //                         $currentWeek = $w;
    //                         break;
    //                     }
    //                 }

    //                 if (!$currentWeek) {
    //                     foreach ($allWeeks as $w) {
    //                         $s = !empty($w['start']) ? \Carbon\Carbon::parse($w['start'], 'Asia/Kolkata') : null;
    //                         $e = !empty($w['end'])   ? \Carbon\Carbon::parse($w['end'],   'Asia/Kolkata') : null;

    //                         if ($s && $e && $now->gte($s) && $now->lte($e)) {
    //                             $currentWeek = $w;
    //                             break;
    //                         }
    //                     }
    //                 }

    //                 // Build sales_period
    //                 if ($currentWeek) {
    //                     $startAt = !empty($currentWeek['start']) ? \Carbon\Carbon::parse($currentWeek['start'], 'Asia/Kolkata') : null;
    //                     $endAt   = !empty($currentWeek['end'])   ? \Carbon\Carbon::parse($currentWeek['end'],   'Asia/Kolkata') : null;

    //                     $daysRemaining = $hoursRemaining = $minutesRemaining = $secondsRemaining = 0;
    //                     $countdownText    = '—';
    //                     $progressPercent  = 0;

    //                     if ($endAt) {
    //                         $diff = $now->diffInSeconds($endAt, false);

    //                         if ($diff > 0) {
    //                             $daysRemaining    = intdiv($diff, 86400);
    //                             $hoursRemaining   = intdiv($diff % 86400, 3600);
    //                             $minutesRemaining = intdiv($diff % 3600, 60);
    //                             $secondsRemaining = $diff % 60;
    //                             $countdownText    = ($daysRemaining > 0)
    //                                 ? "{$daysRemaining}d {$hoursRemaining}h {$minutesRemaining}m"
    //                                 : "{$hoursRemaining}h {$minutesRemaining}m {$secondsRemaining}s";
    //                         } elseif ($startAt && $now->between($startAt, $endAt)) {
    //                             $countdownText = 'Settles Today';
    //                         } else {
    //                             $countdownText = 'Settled';
    //                         }
    //                     }

    //                     if ($startAt && $endAt && $startAt->lt($endAt)) {
    //                         $total   = $endAt->timestamp - $startAt->timestamp;
    //                         $elapsed = $now->timestamp - $startAt->timestamp;
    //                         $progressPercent = $total > 0 ? round(min(100, max(0, ($elapsed / $total) * 100)), 1) : 0;
    //                     }

    //                     $yearForWeek = (int) ($calendar['year'] ?? now()->year);
    //                     $weekNo      = (int) ($currentWeek['week_no'] ?? 0);

    //                     $salesPeriod = [
    //                         'year'              => $yearForWeek,
    //                         'week_no'           => $weekNo,
    //                         'week_label'        => sprintf('%d-W%02d', $yearForWeek, $weekNo),
    //                         'start'             => $currentWeek['start']       ?? null,
    //                         'end'               => $currentWeek['end']         ?? null,
    //                         'payout_date'       => $currentWeek['payout_date'] ?? null,
    //                         'is_current'        => (bool) ($currentWeek['is_current'] ?? false),
    //                         'is_settled'        => (bool) ($currentWeek['is_settled'] ?? false),
    //                         'days_remaining'    => $daysRemaining,
    //                         'hours_remaining'   => $hoursRemaining,
    //                         'minutes_remaining' => $minutesRemaining,
    //                         'seconds_remaining' => $secondsRemaining,
    //                         'countdown_text'    => $countdownText,
    //                         'progress_percent'  => $progressPercent,
    //                     ];
    //                 }

    //                 // Build sales_calendar_history (current + previous 8 weeks)
    //                 if (!empty($allWeeks)) {
    //                     $currentWeekStart = $currentWeek['start'] ?? null;

    //                     $filteredWeeks = array_filter($allWeeks, function ($w) use ($currentWeekStart) {
    //                         if (!$currentWeekStart) return true;
    //                         return strcmp($w['start'] ?? '', $currentWeekStart) <= 0;
    //                     });

    //                     usort($filteredWeeks, fn($a, $b) => strcmp($b['start'] ?? '', $a['start'] ?? ''));

    //                     $historySlice = array_slice($filteredWeeks, 0, 9);

    //                     foreach ($historySlice as $w) {
    //                         $yearForWeek = (int) ($calendar['year'] ?? now()->year);
    //                         $weekNo      = (int) ($w['week_no'] ?? 0);

    //                         $salesCalendarHistory[] = [
    //                             'year'        => $yearForWeek,
    //                             'week_no'     => $weekNo,
    //                             'week_label'  => sprintf('%d-W%02d', $yearForWeek, $weekNo),
    //                             'start'       => $w['start']       ?? null,
    //                             'end'         => $w['end']         ?? null,
    //                             'payout_date' => $w['payout_date'] ?? null,
    //                             'is_current'  => (bool) ($w['is_current'] ?? false),
    //                             'is_settled'  => (bool) ($w['is_settled'] ?? false),
    //                         ];
    //                     }
    //                 }

    //                 //  NEW: Enrich with actual sales data from pointTxs
    //                 if (!empty($salesCalendarHistory) && !empty($user->distributor_id)) {
    //                     try {
    //                         $baIdForHistory = $user->distributor_id;

    //                         $oldestWeekStart = \Carbon\Carbon::parse(
    //                             end($salesCalendarHistory)['start'],
    //                             'Asia/Kolkata'
    //                         );

    //                         $allTxs  = [];
    //                         $afterId = 0;
    //                         $guard   = 0;

    //                         do {
    //                             try {
    //                                 $resp = $this->ignite->pointTxs($baIdForHistory, $afterId, 500);
    //                             } catch (\Throwable $e) {
    //                                 Log::warning('pointTxs fetch failed in sales history', [
    //                                     'ba_id' => $baIdForHistory,
    //                                     'error' => $e->getMessage(),
    //                                 ]);
    //                                 break;
    //                             }

    //                             if (($resp['code'] ?? null) !== ResultCode::OK->value) break;

    //                             $batch = $resp['data']['rows'] ?? [];
    //                             if (empty($batch)) break;

    //                             $shouldBreak = false;
    //                             foreach ($batch as $row) {
    //                                 $created = $row['created_at'] ?? null;
    //                                 if (!$created) continue;

    //                                 $dt = \Carbon\Carbon::parse($created, 'Asia/Hong_Kong')
    //                                     ->setTimezone('Asia/Kolkata');

    //                                 if ($dt->lt($oldestWeekStart)) {
    //                                     $shouldBreak = true;
    //                                     break;
    //                                 }

    //                                 $allTxs[] = $row;
    //                             }

    //                             if ($shouldBreak) break;

    //                             $afterId = (int) end($batch)['id'];
    //                             $guard++;
    //                         } while (!empty($resp['data']['has_more']) && $guard < 200);

    //                         // Bucket transactions by week
    //                         $weekBuckets = [];
    //                         foreach ($salesCalendarHistory as $w) {
    //                             $weekBuckets[$w['week_no']] = [
    //                                 'cash_bal'   => 0,
    //                                 'green_bal'  => 0,
    //                                 'yellow_bal' => 0,
    //                                 'blue_bal'   => 0,
    //                                 'pv1_bal'    => 0,
    //                                 'pv2_bal'    => 0,
    //                                 'tx_count'   => 0,
    //                             ];
    //                         }

    //                         foreach ($allTxs as $tx) {
    //                             $created = $tx['created_at'] ?? null;
    //                             if (!$created) continue;

    //                             $dt = \Carbon\Carbon::parse($created, 'Asia/Hong_Kong')
    //                                 ->setTimezone('Asia/Kolkata');

    //                             $matchedWeekNo = null;
    //                             foreach ($salesCalendarHistory as $w) {
    //                                 if (empty($w['start']) || empty($w['end'])) continue;

    //                                 $ws = \Carbon\Carbon::parse($w['start'], 'Asia/Kolkata');
    //                                 $we = \Carbon\Carbon::parse($w['end'],   'Asia/Kolkata');

    //                                 if ($dt->gte($ws) && $dt->lte($we)) {
    //                                     $matchedWeekNo = $w['week_no'];
    //                                     break;
    //                                 }
    //                             }

    //                             if ($matchedWeekNo === null) continue;

    //                             $weekBuckets[$matchedWeekNo]['tx_count']++;

    //                             $point = $tx['point_type'] ?? '';
    //                             $amt   = (float) ($tx['amount'] ?? 0);

    //                             if (isset($weekBuckets[$matchedWeekNo][$point])) {
    //                                 $weekBuckets[$matchedWeekNo][$point] += $amt;
    //                             }
    //                         }

    //                         // Enrich sales_calendar_history
    //                         $usdRateForHistory = (float) \App\Models\Setting::where('group', 'exchange_rate')
    //                             ->where('key', 'usd_to_inr')->value('value') ?: 0;

    //                         foreach ($salesCalendarHistory as &$week) {
    //                             $weekNo = $week['week_no'];
    //                             $b      = $weekBuckets[$weekNo] ?? [];
    //                             $cash   = (float) ($b['cash_bal'] ?? 0);

    //                             $week['cash_commission_usd'] = round($cash, 4);
    //                             $week['cash_commission_inr'] = round($cash * $usdRateForHistory, 2);
    //                             $week['green_coin']          = round((float) ($b['green_bal']  ?? 0), 4);
    //                             $week['yellow_coin']         = round((float) ($b['yellow_bal'] ?? 0), 4);
    //                             $week['blue_coin']           = round((float) ($b['blue_bal']   ?? 0), 4);
    //                             $week['cv_left']             = round((float) ($b['pv1_bal']    ?? 0), 4);
    //                             $week['cv_right']            = round((float) ($b['pv2_bal']    ?? 0), 4);
    //                             $week['tx_count']            = (int) ($b['tx_count'] ?? 0);
    //                         }
    //                         unset($week);
    //                     } catch (\Throwable $e) {
    //                         Log::warning('sales history enrichment failed', [
    //                             'ba_id' => $user->distributor_id ?? null,
    //                             'error' => $e->getMessage(),
    //                         ]);
    //                     }
    //                 }
    //             }
    //         } catch (\Throwable $e) {
    //             Log::warning('sales_period / sales_calendar_history build failed', [
    //                 'error' => $e->getMessage(),
    //             ]);
    //         }

    //         // ---------------------------------------------------------------
    //         // Response
    //         // ---------------------------------------------------------------
    //         $result = [
    //             'user_id'        => $user->id,
    //             'full_name'      => $user->full_name,
    //             'email'          => $user->email,
    //             'phone'          => $user->phone,
    //             'distributor_id' => $cleanDistributorId,

    //             // Orders
    //             'total_orders'              => (int) $stats->total_orders,
    //             'total_amount_mrp'          => (float) $stats->total_amount_mrp,
    //             'total_amount_mrp_currency' => 'INR',
    //             'total_savings'             => (float) $stats->total_savings,
    //             'total_savings_currency'    => 'INR',

    //             // CV & Coins
    //             'total_cv'              => number_format($igniteCv, 2, '.', ''),
    //             'total_cv_unit'         => 'CV',
    //             'total_coins_redeemed'  => (int) $totalCoinsRedeemed,

    //             // Rank
    //             'current_rank_name'     => $currentRankName,
    //             'next_rank_name'        => $nextRankName,
    //             'rank_progress_percent' => $rankProgressPercentage,
    //             'next_rank_blocking'    => $blockingConditions,

    //             // Sales Period
    //             'sales_period'           => $salesPeriod,

    //             // Sales Calendar History (with actual CV/commission/coins)
    //             'sales_calendar_history' => $salesCalendarHistory,

    //             'account_type' => $user->account_type,
    //             'joined_at'    => $user->created_at?->toDateTimeString(),
    //             'rank_progress' => $rankProgress,
    //         ];

    //         return response()->json([
    //             'success' => true,
    //             'data'    => $result,
    //             'message' => 'Distributor stats retrieved successfully',
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('getDistributorStats failed', [
    //             'user_id' => Auth::id(),
    //             'error'   => $e->getMessage(),
    //             'trace'   => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to retrieve distributor stats',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function getDistributorStats(Request $request)
    {
        try {
            $authUser = Auth::user();

            if (!$authUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated. Please login first.',
                    'data'    => [],
                ], 401);
            }

            if ($authUser->account_type !== 'distributor') {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied. Only distributors can access this data.',
                    'data'    => [],
                ], 403);
            }

            $userId = $authUser->id;

            $user = User::where('account_type', 'distributor')
                ->where('id', $userId)
                ->first();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Distributor not found',
                    'data'    => [],
                ], 404);
            }

            // Clean distributor_id for response (strip "-001" style suffix)
            $cleanDistributorId = null;
            if (!empty($user->distributor_id)) {
                $cleanDistributorId = preg_replace('/-\d+$/', '', $user->distributor_id);
            }

            // ---------------------------------------------------------------
            // Local order stats
            // ---------------------------------------------------------------
            $stats = DB::table('orders as o')
                ->join('order_lines as ol', 'o.id', '=', 'ol.order_id')
                ->join('products as p', 'ol.product_id', '=', 'p.id')
                ->where('o.user_id', $userId)
                ->where('o.status', '!=', 'cancelled')
                ->select([
                    DB::raw('COUNT(DISTINCT o.id) as total_orders'),
                    DB::raw('COALESCE(SUM(COALESCE(p.distributor_mrp, 0) * ol.quantity), 0) as total_amount_mrp'),
                    DB::raw('COALESCE(SUM((COALESCE(p.distributor_mrp, 0) - COALESCE(p.distributor_price, 0)) * ol.quantity), 0) as total_savings'),
                ])
                ->first();

            // ---------------------------------------------------------------
            // Ignite: rank progress, CV, coins redeemed, pay rank
            // ---------------------------------------------------------------
            $rankProgress           = null;
            $totalCoinsRedeemed     = 0;
            $igniteCv               = 0;
            $currentRankName        = 'Unranked';
            $nextRankName           = 'N/A';
            $rankProgressPercentage = 0;
            $blockingConditions     = [];

            // NEW: pay_rank fields
            $payRankNo      = 0;
            $payRankName    = 'Unranked';
            $eligibleRankNo = 0;
            $baseRankNo     = 0;

            if ($user->distributor_id) {
                $baId = $user->distributor_id;

                // 1. Rank progress
                try {
                    $response = $this->ignite->rankProgress($baId);

                    if (($response['code'] ?? null) === ResultCode::OK->value) {
                        $rankProgress  = $response['data'] ?? [];
                        $ranks         = $rankProgress['ranks'] ?? [];
                        $currentRankNo = (int) ($rankProgress['current']['rank_no'] ?? 0);

                        // NEW: pay_rank from current
                        $payRankNo      = $currentRankNo;
                        $eligibleRankNo = (int) ($rankProgress['current']['eligible_rank_no'] ?? 0);
                        $baseRankNo     = (int) ($rankProgress['current']['base_rank_no']     ?? 0);

                        foreach ($ranks as $rank) {
                            if ((int) ($rank['rank_no'] ?? 0) === $currentRankNo) {
                                $currentRankName = $rank['name'] ?? $currentRankName;
                                break;
                            }
                        }

                        // NEW: pay_rank name resolves from same rank_no
                        $payRankName = $currentRankName;

                        foreach ($ranks as $rank) {
                            if (isset($rank['conditions']['direct_cv']['current'])) {
                                $igniteCv = (float) $rank['conditions']['direct_cv']['current'];
                                break;
                            }
                        }

                        $sorted = $ranks;
                        usort($sorted, fn($a, $b) => (int)($a['rank_no'] ?? 0) <=> (int)($b['rank_no'] ?? 0));

                        $nextRankData = null;
                        foreach ($sorted as $rank) {
                            if ((int) ($rank['rank_no'] ?? 0) > $currentRankNo) {
                                $nextRankData = $rank;
                                break;
                            }
                        }

                        if ($nextRankData !== null) {
                            $nextRankName = $nextRankData['name'] ?? 'N/A';

                            $metCount   = 0;
                            $totalCount = 0;

                            $conditionLabels = [
                                'steps'               => 'Pairing Steps',
                                'direct_cv'           => 'Direct CV',
                                'downlines_one_below' => 'Downlines (1 below)',
                                'downlines_two_below' => 'Downlines (2 below)',
                                'tenure'              => 'Tenure (months)',
                            ];

                            foreach ($conditionLabels as $key => $label) {
                                if (!isset($nextRankData['conditions'][$key])) {
                                    continue;
                                }

                                $totalCount++;
                                $cond = $nextRankData['conditions'][$key];

                                if (!empty($cond['met'])) {
                                    $metCount++;
                                } else {
                                    $blockingConditions[] = [
                                        'key'      => $key,
                                        'label'    => $label,
                                        'current'  => $cond['current']  ?? 0,
                                        'required' => $cond['required'] ?? 0,
                                    ];
                                }
                            }

                            $rankProgressPercentage = $totalCount > 0
                                ? (int) round(($metCount / $totalCount) * 100)
                                : 0;
                        } else {
                            $nextRankName = 'Max Rank Achieved';
                            $rankProgressPercentage = 100;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Ignite rankProgress failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
                }

                // 2. Coins redeemed (paginated)
                try {
                    $afterId = 0;
                    $guard   = 0;

                    do {
                        $txResp = $this->ignite->pointTxs($baId, $afterId, 500);
                        $rows   = $txResp['data']['rows'] ?? [];

                        foreach ($rows as $tx) {
                            $txType    = $tx['tx_type']    ?? null;
                            $pointType = $tx['point_type'] ?? null;

                            if ($txType === 'cr' && in_array($pointType, ['yellow_bal', 'blue_bal', 'green_bal'], true)) {
                                $totalCoinsRedeemed += abs((float) ($tx['amount'] ?? 0));
                            }
                        }

                        if (empty($rows) || !($txResp['data']['has_more'] ?? false)) {
                            break;
                        }

                        $afterId = (int) end($rows)['id'];
                        $guard++;
                    } while ($guard < 100);
                } catch (\Throwable $e) {
                    Log::warning('Ignite pointTxs failed', ['ba_id' => $baId, 'error' => $e->getMessage()]);
                }
            }

            // ---------------------------------------------------------------
            // Sales Period + Calendar History (with actual sales data)
            // ---------------------------------------------------------------
            $salesPeriod          = null;
            $salesCalendarHistory = [];

            try {
                $currentYear = (int) now()->year;
                $calendar    = $this->getSalesCalendar($currentYear);

                // Year boundary fallback
                if (!$calendar || !$this->calendarHasCurrentWeek($calendar)) {
                    $prevCalendar = $this->getSalesCalendar($currentYear - 1);
                    if ($prevCalendar && $this->calendarHasCurrentWeek($prevCalendar)) {
                        $calendar = $prevCalendar;
                    }
                }

                if ($calendar) {
                    // Flatten weeks
                    $allWeeks = [];
                    foreach (($calendar['all_months'] ?? []) as $month) {
                        foreach (($month['weeks'] ?? []) as $w) {
                            $allWeeks[] = $w;
                        }
                    }

                    usort($allWeeks, fn($a, $b) => strcmp($a['start'] ?? '', $b['start'] ?? ''));

                    // Find current week
                    $now         = \Carbon\Carbon::now('Asia/Kolkata');
                    $currentWeek = null;

                    foreach ($allWeeks as $w) {
                        if (!empty($w['is_current'])) {
                            $currentWeek = $w;
                            break;
                        }
                    }

                    if (!$currentWeek) {
                        foreach ($allWeeks as $w) {
                            $s = !empty($w['start']) ? \Carbon\Carbon::parse($w['start'], 'Asia/Kolkata') : null;
                            $e = !empty($w['end'])   ? \Carbon\Carbon::parse($w['end'],   'Asia/Kolkata') : null;

                            if ($s && $e && $now->gte($s) && $now->lte($e)) {
                                $currentWeek = $w;
                                break;
                            }
                        }
                    }

                    // Build sales_period
                    if ($currentWeek) {
                        $startAt = !empty($currentWeek['start']) ? \Carbon\Carbon::parse($currentWeek['start'], 'Asia/Kolkata') : null;
                        $endAt   = !empty($currentWeek['end'])   ? \Carbon\Carbon::parse($currentWeek['end'],   'Asia/Kolkata') : null;

                        $daysRemaining = $hoursRemaining = $minutesRemaining = $secondsRemaining = 0;
                        $countdownText    = '—';
                        $progressPercent  = 0;

                        if ($endAt) {
                            $diff = $now->diffInSeconds($endAt, false);

                            if ($diff > 0) {
                                $daysRemaining    = intdiv($diff, 86400);
                                $hoursRemaining   = intdiv($diff % 86400, 3600);
                                $minutesRemaining = intdiv($diff % 3600, 60);
                                $secondsRemaining = $diff % 60;
                                $countdownText    = ($daysRemaining > 0)
                                    ? "{$daysRemaining}d {$hoursRemaining}h {$minutesRemaining}m"
                                    : "{$hoursRemaining}h {$minutesRemaining}m {$secondsRemaining}s";
                            } elseif ($startAt && $now->between($startAt, $endAt)) {
                                $countdownText = 'Settles Today';
                            } else {
                                $countdownText = 'Settled';
                            }
                        }

                        if ($startAt && $endAt && $startAt->lt($endAt)) {
                            $total   = $endAt->timestamp - $startAt->timestamp;
                            $elapsed = $now->timestamp - $startAt->timestamp;
                            $progressPercent = $total > 0 ? round(min(100, max(0, ($elapsed / $total) * 100)), 1) : 0;
                        }

                        $yearForWeek = (int) ($calendar['year'] ?? now()->year);
                        $weekNo      = (int) ($currentWeek['week_no'] ?? 0);

                        $salesPeriod = [
                            'year'              => $yearForWeek,
                            'week_no'           => $weekNo,
                            'week_label'        => sprintf('%d-W%02d', $yearForWeek, $weekNo),
                            'start'             => $currentWeek['start']       ?? null,
                            'end'               => $currentWeek['end']         ?? null,
                            'payout_date'       => $currentWeek['payout_date'] ?? null,
                            'is_current'        => (bool) ($currentWeek['is_current'] ?? false),
                            'is_settled'        => (bool) ($currentWeek['is_settled'] ?? false),
                            'days_remaining'    => $daysRemaining,
                            'hours_remaining'   => $hoursRemaining,
                            'minutes_remaining' => $minutesRemaining,
                            'seconds_remaining' => $secondsRemaining,
                            'countdown_text'    => $countdownText,
                            'progress_percent'  => $progressPercent,
                        ];
                    }

                    // Build sales_calendar_history (current + previous 8 weeks)
                    if (!empty($allWeeks)) {
                        $currentWeekStart = $currentWeek['start'] ?? null;

                        $filteredWeeks = array_filter($allWeeks, function ($w) use ($currentWeekStart) {
                            if (!$currentWeekStart) return true;
                            return strcmp($w['start'] ?? '', $currentWeekStart) <= 0;
                        });

                        usort($filteredWeeks, fn($a, $b) => strcmp($b['start'] ?? '', $a['start'] ?? ''));

                        $historySlice = array_slice($filteredWeeks, 0, 9);

                        foreach ($historySlice as $w) {
                            $yearForWeek = (int) ($calendar['year'] ?? now()->year);
                            $weekNo      = (int) ($w['week_no'] ?? 0);

                            $salesCalendarHistory[] = [
                                'year'        => $yearForWeek,
                                'week_no'     => $weekNo,
                                'week_label'  => sprintf('%d-W%02d', $yearForWeek, $weekNo),
                                'start'       => $w['start']       ?? null,
                                'end'         => $w['end']         ?? null,
                                'payout_date' => $w['payout_date'] ?? null,
                                'is_current'  => (bool) ($w['is_current'] ?? false),
                                'is_settled'  => (bool) ($w['is_settled'] ?? false),
                            ];
                        }
                    }

                    // Enrich with actual sales data from pointTxs
                    if (!empty($salesCalendarHistory) && !empty($user->distributor_id)) {
                        try {
                            $baIdForHistory = $user->distributor_id;

                            $oldestWeekStart = \Carbon\Carbon::parse(
                                end($salesCalendarHistory)['start'],
                                'Asia/Kolkata'
                            );

                            $allTxs  = [];
                            $afterId = 0;
                            $guard   = 0;

                            do {
                                try {
                                    $resp = $this->ignite->pointTxs($baIdForHistory, $afterId, 500);
                                } catch (\Throwable $e) {
                                    Log::warning('pointTxs fetch failed in sales history', [
                                        'ba_id' => $baIdForHistory,
                                        'error' => $e->getMessage(),
                                    ]);
                                    break;
                                }

                                if (($resp['code'] ?? null) !== ResultCode::OK->value) break;

                                $batch = $resp['data']['rows'] ?? [];
                                if (empty($batch)) break;

                                $shouldBreak = false;
                                foreach ($batch as $row) {
                                    $created = $row['created_at'] ?? null;
                                    if (!$created) continue;

                                    $dt = \Carbon\Carbon::parse($created, 'Asia/Hong_Kong')
                                        ->setTimezone('Asia/Kolkata');

                                    if ($dt->lt($oldestWeekStart)) {
                                        $shouldBreak = true;
                                        break;
                                    }

                                    $allTxs[] = $row;
                                }

                                if ($shouldBreak) break;

                                $afterId = (int) end($batch)['id'];
                                $guard++;
                            } while (!empty($resp['data']['has_more']) && $guard < 200);

                            // Bucket transactions by week
                            $weekBuckets = [];
                            foreach ($salesCalendarHistory as $w) {
                                $weekBuckets[$w['week_no']] = [
                                    'cash_bal'   => 0,
                                    'green_bal'  => 0,
                                    'yellow_bal' => 0,
                                    'blue_bal'   => 0,
                                    'pv1_bal'    => 0,
                                    'pv2_bal'    => 0,
                                    'tx_count'   => 0,
                                ];
                            }

                            foreach ($allTxs as $tx) {
                                $created = $tx['created_at'] ?? null;
                                if (!$created) continue;

                                $dt = \Carbon\Carbon::parse($created, 'Asia/Hong_Kong')
                                    ->setTimezone('Asia/Kolkata');

                                $matchedWeekNo = null;
                                foreach ($salesCalendarHistory as $w) {
                                    if (empty($w['start']) || empty($w['end'])) continue;

                                    $ws = \Carbon\Carbon::parse($w['start'], 'Asia/Kolkata');
                                    $we = \Carbon\Carbon::parse($w['end'],   'Asia/Kolkata');

                                    if ($dt->gte($ws) && $dt->lte($we)) {
                                        $matchedWeekNo = $w['week_no'];
                                        break;
                                    }
                                }

                                if ($matchedWeekNo === null) continue;

                                $weekBuckets[$matchedWeekNo]['tx_count']++;

                                $point = $tx['point_type'] ?? '';
                                $amt   = (float) ($tx['amount'] ?? 0);

                                if (isset($weekBuckets[$matchedWeekNo][$point])) {
                                    $weekBuckets[$matchedWeekNo][$point] += $amt;
                                }
                            }

                            // Enrich sales_calendar_history
                            $usdRateForHistory = (float) \App\Models\Setting::where('group', 'exchange_rate')
                                ->where('key', 'usd_to_inr')->value('value') ?: 0;

                            foreach ($salesCalendarHistory as &$week) {
                                $weekNo = $week['week_no'];
                                $b      = $weekBuckets[$weekNo] ?? [];
                                $cash   = (float) ($b['cash_bal'] ?? 0);

                                $week['cash_commission_usd'] = round($cash, 4);
                                $week['cash_commission_inr'] = round($cash * $usdRateForHistory, 2);
                                $week['green_coin']          = round((float) ($b['green_bal']  ?? 0), 4);
                                $week['yellow_coin']         = round((float) ($b['yellow_bal'] ?? 0), 4);
                                $week['blue_coin']           = round((float) ($b['blue_bal']   ?? 0), 4);
                                $week['cv_left']             = round((float) ($b['pv1_bal']    ?? 0), 4);
                                $week['cv_right']            = round((float) ($b['pv2_bal']    ?? 0), 4);
                                $week['tx_count']            = (int) ($b['tx_count'] ?? 0);
                            }
                            unset($week);
                        } catch (\Throwable $e) {
                            Log::warning('sales history enrichment failed', [
                                'ba_id' => $user->distributor_id ?? null,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('sales_period / sales_calendar_history build failed', [
                    'error' => $e->getMessage(),
                ]);
            }

            // Sales-week pending network CV is independent of the existing settled ledger buckets.
            if ($user->distributor_id && ($salesCalendarHistory || $salesPeriod)) {
                $weeklyBuckets = $this->getFloatingCvBySalesWeek($user->distributor_id);
                foreach ($salesCalendarHistory as &$historyWeek) {
                    $weeklyCv = $this->buildWeeklyCvResult(
                        (int) $historyWeek['year'], (int) $historyWeek['week_no'],
                        $historyWeek, $weeklyBuckets
                    );
                    $historyWeek['weekly_cv'] = $weeklyCv;
                    $historyWeek['weekly_left_cv'] = $weeklyCv['left_cv'];
                    $historyWeek['weekly_right_cv'] = $weeklyCv['right_cv'];
                }
                unset($historyWeek);
                if ($salesPeriod) {
                    $weeklyCv = $this->buildWeeklyCvResult(
                        (int) $salesPeriod['year'], (int) $salesPeriod['week_no'],
                        $salesPeriod, $weeklyBuckets
                    );
                    $salesPeriod['weekly_cv'] = $weeklyCv;
                    $salesPeriod['weekly_left_cv'] = $weeklyCv['left_cv'];
                    $salesPeriod['weekly_right_cv'] = $weeklyCv['right_cv'];
                }
            }

            // ---------------------------------------------------------------
            // Response
            // ---------------------------------------------------------------
            $result = [
                'user_id'        => $user->id,
                'full_name'      => $user->full_name,
                'email'          => $user->email,
                'phone'          => $user->phone,
                'distributor_id' => $cleanDistributorId,

                // Orders
                'total_orders'              => (int) $stats->total_orders,
                'total_amount_mrp'          => (float) $stats->total_amount_mrp,
                'total_amount_mrp_currency' => 'INR',
                'total_savings'             => (float) $stats->total_savings,
                'total_savings_currency'    => 'INR',

                // CV & Coins
                'total_cv'              => number_format($igniteCv, 2, '.', ''),
                'total_cv_unit'         => 'CV',
                'total_coins_redeemed'  => (int) $totalCoinsRedeemed,

                // Rank
                'current_rank_name'     => $currentRankName,
                'next_rank_name'        => $nextRankName,
                'rank_progress_percent' => $rankProgressPercentage,
                'next_rank_blocking'    => $blockingConditions,

                // NEW: pay_rank (commission calculation me use hone wala rank)
                'pay_rank_no'      => $payRankNo,
                'pay_rank_name'    => $payRankName,
                'eligible_rank_no' => $eligibleRankNo,
                'base_rank_no'     => $baseRankNo,

                // Sales Period
                'sales_period'           => $salesPeriod,

                // Sales Calendar History (with actual CV/commission/coins)
                'sales_calendar_history' => $salesCalendarHistory,

                'account_type' => $user->account_type,
                'joined_at'    => $user->created_at?->toDateTimeString(),
                'rank_progress' => $rankProgress,
            ];

            return response()->json([
                'success' => true,
                'data'    => $result,
                'message' => 'Distributor stats retrieved successfully',
            ]);
        } catch (\Throwable $e) {
            Log::error('getDistributorStats failed', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve distributor stats',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if a sales calendar has at least one week marked is_current.
     *
     * @param  array  $calendar
     * @return bool
     */
    private function calendarHasCurrentWeek(array $calendar): bool
    {
        foreach (($calendar['all_months'] ?? []) as $month) {
            foreach (($month['weeks'] ?? []) as $w) {
                if (!empty($w['is_current'])) {
                    return true;
                }
            }
        }
        return false;
    }

    public function directRedeemCoin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'coins_to_redeem' => 'required|integer|min:1',
            'point_type'      => 'required|in:yellow_bal,blue_bal',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $user = Auth::user();
        if (!$user->isDistributor() || empty($user->distributor_id)) {
            return response()->json(['success' => false, 'message' => 'Not a distributor'], 422);
        }

        $coins = (int) $request->coins_to_redeem;
        $pointType = $request->point_type;

        $minBand = $pointType === 'yellow_bal' ? 1 : 4;
        if ($coins < $minBand) {
            return response()->json([
                'success' => false,
                'message' => "Minimum {$minBand} coins required for {$pointType}"
            ], 422);
        }

        $ignite = app(\App\Sdks\Partner\IgniteClient::class);

        $ref = 'DASH-' . $user->distributor_id . '-' . $pointType . '-' . $coins . '-' . time();

        try {
            $response = $ignite->redeemCoin(
                $user->distributor_id,
                $pointType,
                $coins,
                $ref
            );
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Ignite unreachable'], 503);
        }

        $code = $response['code'] ?? null;

        if ($code === ResultCode::CONVERT_DISABLED->value) {
            return response()->json(['success' => false, 'message' => 'Coin redemption is currently disabled by Ignite.'], 422);
        }
        if ($code === ResultCode::REDEMPTION_REFUSED->value) {
            return response()->json(['success' => false, 'message' => $response['msg'] ?? 'Redemption refused (Insufficient balance or invalid band).'], 422);
        }
        if ($code === ResultCode::NETWORK_BUSY->value) {
            return response()->json(['success' => false, 'message' => 'Settlement in progress. Try after some time.'], 503);
        }
        if ($code !== ResultCode::OK->value) {
            return response()->json(['success' => false, 'message' => $response['msg'] ?? 'Redemption failed'], 422);
        }

        $cashAmountUsd = (float) ($response['data']['cash_amount'] ?? 0);
        $redemptionId  = $response['data']['redemption_id'] ?? null;

        $usdRate = (float) \App\Models\Setting::where('group', 'exchange_rate')->where('key', 'usd_to_inr')->value('value') ?: 0;
        $actualInr = round($cashAmountUsd * $usdRate, 2);

        $localRedemption = \App\Models\CoinRedemption::create([
            'user_id'              => $user->id,
            'point_type'           => $pointType,
            'coins_used'           => $coins,
            'amount_redeemed'      => $actualInr,
            'status'               => 'authorized',
            'api_authorization_id' => (string) $redemptionId,
            'authorized_at'        => now(),
        ]);

        Cache::forget("ignite_member_{$user->distributor_id}");

        return response()->json([
            'success'         => true,
            'message'         => 'Coins redeemed successfully!',
            'currency'        => ['base' => 'USD', 'display' => 'INR', 'exchange_rate' => $usdRate],
            'data' => [
                'coins_used'         => $coins,
                'amount_redeemed_usd' => round($cashAmountUsd, 2),
                'amount_redeemed_inr' => $actualInr,
                'amount_redeemed'    => $actualInr,   // backward-compat
                'redemption_id'      => $localRedemption->id,
            ]
        ]);
    }

    /**
     * Get full wallet data for the UI (Balances + Transactions + Withdrawals) with INR conversion.
     */
    /**
     * Get complete wallet details for the authenticated distributor.
     *
     * Returns balances (cash, green/yellow/blue coins), transaction history,
     * withdrawal records with TDS breakdown, and exchange rate information.
     *
     * Amounts in the transaction history are always returned as positive values.
     * The direction of movement (money in/out) is indicated by the
     * `direction` field (`credit` or `debit`) instead of a negative sign,
     * so the UI can render colour/arrows without relying on signed numbers.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    
      public function getWalletDetails(Request $request)
    {
        $user = $request->user();
    
        if (!$user || empty($user->distributor_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Not registered on Ignite'
            ], 422);
        }
    
        // Optional pagination - existing frontend remains compatible.
        $validator = Validator::make($request->query(), [
            'after_id' => 'sometimes|integer|min:0',
            'limit' => 'sometimes|integer|min:1|max:500',
        ]);
    
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }
    
        $baId = $user->distributor_id;
    
        $requestedAfterId = (int) $request->query('after_id', 0);
        $requestedLimit = (int) $request->query('limit', 100);
    
        try {
    
            // ==================================================
            // 1. IGNITE MEMBER DETAILS
            // ==================================================
    
            $memberResp = $this->ignite->memberDetails($baId);
    
            if (
                ($memberResp['code'] ?? null) !== ResultCode::OK->value
                || !is_array($memberResp['data'] ?? null)
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to fetch wallet balances from Ignite'
                ], 422);
            }
    
            $member = $memberResp['data'];
    
            // ==================================================
            // 2. DYNAMIC EXCHANGE RATE
            // ==================================================
    
            $usdRate = (float) Cache::remember(
                'usd_to_inr_rate',
                3600,
                function () {
                    return \App\Models\Setting::where(
                        'group',
                        'exchange_rate'
                    )
                        ->where('key', 'usd_to_inr')
                        ->value('value') ?: 0;
                }
            );
    
            if (!is_finite($usdRate) || $usdRate <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Exchange rate not configured. Contact admin.'
                ], 500);
            }
    
            // ==================================================
            // 3. PAN BASED TDS - SAME AS COMMISSION EXPORT
            // ==================================================
    
            $profile = \App\Models\DistributorProfile::where(
                'user_id',
                $user->id
            )->first();
    
            $gstIn = $profile?->gst_in;
    
            $panVerified = (bool) (
                $profile?->pan_verified ?? false
            );
    
            $panNumber = trim(
                (string) $user->complete_pan_card
            );
    
            $panHash = trim(
                (string) ($profile?->pan_hash ?? '')
            );
    
            $hasPan = (
                $panNumber !== '' &&
                $panNumber !== '-'
            ) || (
                $panHash !== '' &&
                $panHash !== '-'
            );
    
            // Same business deduction rule as finance export.
            $tdsRate = $hasPan ? 0.02 : 0.20;
            $tdsSection = $hasPan ? '194-O' : '194J';
    
            $tdsRatePercent = round($tdsRate * 100, 2);
    
            // ==================================================
            // COMMON TDS CALCULATOR
            // ==================================================
    
            $calculateTds = static function (
                float $grossUsd,
                float $grossInr
            ) use ($tdsRate): array {
    
                $grossUsd = round($grossUsd, 4);
                $grossInr = round($grossInr, 2);
    
                $tdsUsd = round(
                    max(0, $grossUsd) * $tdsRate,
                    4
                );
    
                $tdsInr = round(
                    max(0, $grossInr) * $tdsRate,
                    2
                );
    
                return [
                    'gross_usd' => $grossUsd,
                    'gross_inr' => $grossInr,
    
                    'tds_usd' => $tdsUsd,
                    'tds_inr' => $tdsInr,
    
                    'net_usd' => round($grossUsd - $tdsUsd, 4),
                    'net_inr' => round($grossInr - $tdsInr, 2),
                ];
            };
    
            // Eligible positive cash commission only.
            $isEligibleCommission = static function (array $tx): bool {
    
                $description = strtolower(
                    trim((string) ($tx['description'] ?? ''))
                );
    
                return (
                    ($tx['point_type'] ?? null) === 'cash_bal'
                    && ($tx['tx_type'] ?? null) === 'comm'
                    && (float) ($tx['amount'] ?? 0) > 0
                    && !str_starts_with($description, 'wd_')
                );
            };
    
            // Matching bonus detection - existing logic.
            $isMatchingBonus = static function (array $tx): bool {
    
                $description = strtolower(
                    (string) ($tx['description'] ?? '')
                );
    
                return (
                    ($tx['point_type'] ?? null) === 'cash_bal'
                    && (
                        str_contains($description, 'matching')
                        || str_contains($description, 'comm_match')
                        || str_contains($description, 'team_bonus')
                    )
                );
            };
    
            // ==================================================
            // 4. IGNITE PLAN RATES
            // ==================================================
    
            $planResp = Cache::remember(
                'ignite_plan_ranks',
                3600,
                function () {
                    try {
                        $resp = $this->ignite->planRanks();
    
                        return (
                            ($resp['code'] ?? null) === ResultCode::OK->value
                        )
                            ? ($resp['data']['plan'] ?? [])
                            : [];
    
                    } catch (\Throwable $e) {
                        return [];
                    }
                }
            );
    
            $yellowSmallRate = (float) (
                $planResp['yellow_usd_small'] ?? 30
            );
    
            $yellowLargeRate = (float) (
                $planResp['yellow_usd_large'] ?? 40
            );
    
            $blueRate = (float) (
                $planResp['blue_usd'] ?? 12.5
            );
    
            $greenRate = (float) (
                $planResp['green_redeem_usd'] ?? 125
            );
    
            // ==================================================
            // 5. FETCH COMPLETE TRANSACTION TOTALS
            // ==================================================
    
            $rawTxs = [];
    
            $afterId = 0;
            $hasMore = false;
            $scanComplete = false;
    
            $retailProfitUsd = 0.0;
            $matchingBonusUsd = 0.0;
    
            // Eligible commission amounts for estimated TDS.
            $retailEligibleUsd = 0.0;
            $retailEligibleInr = 0.0;
    
            $matchingEligibleUsd = 0.0;
            $matchingEligibleInr = 0.0;
    
            $matchingTotalCount = 0;
            $totalTransactionCount = 0;
    
            // Pagination safety limit: 50,000 records.
            for ($page = 0; $page < 100; $page++) {
    
                $txResp = $this->ignite->pointTxs(
                    $baId,
                    $afterId,
                    500
                );
    
                if (
                    ($txResp['code'] ?? null) !== ResultCode::OK->value
                ) {
                    throw new \RuntimeException(
                        'Failed to fetch Ignite transactions.'
                    );
                }
    
                $txData = $txResp['data'] ?? [];
    
                if (
                    !is_array($txData['rows'] ?? null)
                    || !is_bool($txData['has_more'] ?? null)
                ) {
                    throw new \RuntimeException(
                        'Invalid Ignite transaction response.'
                    );
                }
    
                $rows = $txData['rows'];
                $apiHasMore = $txData['has_more'];
    
                $lastId = $afterId;
    
                foreach ($rows as $tx) {
    
                    $txId = (int) ($tx['id'] ?? 0);
    
                    if ($txId <= $lastId) {
                        throw new \RuntimeException(
                            'Invalid or repeated Ignite transaction cursor.'
                        );
                    }
    
                    $lastId = $txId;
    
                    $rawAmount = $tx['amount'] ?? null;
    
                    if (
                        !is_numeric($rawAmount)
                        || !is_finite((float) $rawAmount)
                    ) {
                        throw new \RuntimeException(
                            'Invalid Ignite transaction amount.'
                        );
                    }
    
                    $amount = (float) $rawAmount;
    
                    $ptype = $tx['point_type'] ?? '';
    
                    $desc = (string) (
                        $tx['description'] ?? ''
                    );
    
                    $eligible = $isEligibleCommission($tx);
    
                    $totalTransactionCount++;
    
                    // ------------------------------------------
                    // Retail profit - complete ledger total
                    // ------------------------------------------
    
                    if (
                        $ptype === 'cash_bal'
                        && $desc === 'comm_retail'
                    ) {
                        $retailProfitUsd += $amount;
    
                        if ($eligible) {
                            $retailEligibleUsd += $amount;
    
                            $retailEligibleInr += round(
                                $amount * $usdRate,
                                2
                            );
                        }
                    }
    
                    // ------------------------------------------
                    // Matching bonus - complete ledger total
                    // ------------------------------------------
    
                    if ($isMatchingBonus($tx)) {
    
                        $matchingBonusUsd += $amount;
                        $matchingTotalCount++;
    
                        if ($eligible) {
                            $matchingEligibleUsd += $amount;
    
                            $matchingEligibleInr += round(
                                $amount * $usdRate,
                                2
                            );
                        }
                    }
    
                    // Collect all ledger rows; sort by date before pagination.
                    $rawTxs[] = $tx;
                }
    
                if (!$apiHasMore) {
                    $scanComplete = true;
                    break;
                }
    
                if ($lastId <= $afterId) {
                    throw new \RuntimeException(
                        'Ignite transaction pagination did not advance.'
                    );
                }
    
                $afterId = $lastId;
            }
    
            // Do not return incorrect totals on incomplete scans.
            if (!$scanComplete) {
                throw new \RuntimeException(
                    'Ignite transaction pagination limit reached.'
                );
            }
    
            // Sort the complete ledger before applying frontend pagination.
            // Ignite returns rows by ID, which is not necessarily transaction-date order.
            $sortDates = [];
            $sortIds = [];

            foreach ($rawTxs as $tx) {
                $date = (string) ($tx['created_at'] ?? '');

                // Ignite timestamps use UTC+8 with optional fractional seconds.
                // Normalize fractional seconds; missing/invalid dates sort last.
                if (preg_match(
                    '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?$/D',
                    $date,
                    $parts
                )) {
                    $sortDates[] = $parts[1] . '.' .
                        str_pad($parts[2] ?? '', 6, '0');
                } else {
                    $sortDates[] = '';
                }

                $sortIds[] = (int) $tx['id'];
            }

            // Latest transaction date first; higher ID breaks timestamp ties.
            array_multisort(
                $sortDates, SORT_DESC, SORT_STRING,
                $sortIds, SORT_DESC, SORT_NUMERIC,
                $rawTxs
            );

            // after_id is the ID of the last row on the previous sorted page.
            $offset = 0;

            if ($requestedAfterId > 0) {
                $cursorIndex = array_search($requestedAfterId, $sortIds, true);

                if ($cursorIndex === false) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid transaction cursor. Reload the first page.',
                    ], 422);
                }

                $offset = $cursorIndex + 1;
            }

            $hasMore = count($rawTxs) > ($offset + $requestedLimit);

            $rawTxs = array_slice(
                $rawTxs,
                $offset,
                $requestedLimit
            );

            // ==================================================
            // 6. PREPARE TRANSACTION RESPONSE
            // ==================================================
    
            $transactions = [];
            $withdrawals = [];
            $matchingbonus = [];
    
            foreach ($rawTxs as $tx) {
    
                $txType = $tx['tx_type'] ?? '';
    
                $category = match ($txType) {
                    'comm' => 'Commission',
                    'cr'   => 'RedeemCoin',
                    'wd'   => 'Withdrawal',
                    'adj'  => 'Adjustment',
                    'pv'   => 'CV',
                    default => ucfirst($txType ?: 'Other'),
                };
    
                $pointType = $tx['point_type'] ?? '';
    
                $description = (string) (
                    $tx['description'] ?? '-'
                );
    
                $amt = (float) $tx['amount'];
    
                $isDebit = $amt < 0;
                $absAmt = abs($amt);
    
                // Keep existing gross wallet transaction amounts.
                $walletChangeUsd = $pointType === 'cash_bal'
                    ? $absAmt
                    : 0;
    
                $walletChangeInr = round(
                    $walletChangeUsd * $usdRate,
                    2
                );
    
                // Coin quantities.
                $greenCoin = $pointType === 'green_bal'
                    ? $absAmt
                    : 0;
    
                $yellowCoin = $pointType === 'yellow_bal'
                    ? $absAmt
                    : 0;
    
                $blueCoin = $pointType === 'blue_bal'
                    ? $absAmt
                    : 0;
    
                $pvCoin = in_array(
                    $pointType,
                    ['pv1_bal', 'pv2_bal'],
                    true
                )
                    ? $absAmt
                    : 0;
    
                // Existing coin value calculation.
                $greenValueInr = round(
                    floor($greenCoin / 6)
                        * $greenRate
                        * $usdRate,
                    2
                );
    
                $yellowValueInr = round(
                    $yellowCoin
                        * (
                            $yellowCoin >= 3
                                ? $yellowLargeRate
                                : $yellowSmallRate
                        )
                        * $usdRate,
                    2
                );
    
                $blueValueInr = round(
                    $blueCoin * $blueRate * $usdRate,
                    2
                );
    
                $isWithdrawal = $txType === 'wd';
    
                $eligibleCommission = $isEligibleCommission($tx);
    
                // ==================================================
                // EXISTING TRANSACTION RESPONSE KEYS
                // ==================================================
    
                $txRow = [
                    'id' => $tx['id'],
    
                    'date' => $tx['created_at'] ?? null,
    
                    'category' => $category,
                    'description' => $description,
    
                    'point_type' => $pointType,
    
                    'direction' => $isDebit
                        ? 'debit'
                        : 'credit',
    
                    'wallet_change_usd' => $walletChangeUsd,
                    'wallet_change_inr' => $walletChangeInr,
    
                    'green_coin' => $greenCoin,
                    'yellow_coin' => $yellowCoin,
                    'blue_coin' => $blueCoin,
                    'pv_coin' => $pvCoin,
    
                    'green_value_inr' => $greenValueInr,
                    'yellow_value_inr' => $yellowValueInr,
                    'blue_value_inr' => $blueValueInr,
    
                    'order_id' => $tx['order_no'] ?? null,
    
                    'related_member' =>
                        $tx['rel_ba_id']
                        ?? $tx['rel_member_id']
                        ?? null,
    
                    // Additional fields.
                    'is_tds_applicable' => false,
                ];
    
                // ==================================================
                // TDS ON ELIGIBLE POSITIVE CASH COMMISSIONS
                // ==================================================
    
                if ($eligibleCommission) {
    
                    $commissionTax = $calculateTds(
                        $amt,
                        round($amt * $usdRate, 2)
                    );
    
                    $txRow['is_tds_applicable'] = true;
    
                    $txRow['tds_section'] = $tdsSection;
    
                    $txRow['tds_rate_percent'] =
                        $tdsRatePercent;
    
                    $txRow['gross_amount_usd'] =
                        $commissionTax['gross_usd'];
    
                    $txRow['gross_amount_inr'] =
                        $commissionTax['gross_inr'];
    
                    $txRow['tds_amount_usd'] =
                        $commissionTax['tds_usd'];
    
                    $txRow['tds_amount_inr'] =
                        $commissionTax['tds_inr'];
    
                    $txRow['net_amount_usd'] =
                        $commissionTax['net_usd'];
    
                    $txRow['net_amount_inr'] =
                        $commissionTax['net_inr'];
    
                    $txRow['is_estimated'] = true;
                }
    
                // ==================================================
                // WITHDRAWAL DETAILS
                // ==================================================
    
                if (
                    $isWithdrawal
                    && $pointType === 'cash_bal'
                    && $isDebit
                ) {
                    $withdrawalTax = $calculateTds(
                        $absAmt,
                        round($absAmt * $usdRate, 2)
                    );
    
                    $grossInr = $withdrawalTax['gross_inr'];
    
                    $tdsAmountInr = $withdrawalTax['tds_inr'];
    
                    $netPayableInr = $withdrawalTax['net_inr'];
    
                    $txRow['is_tds_applicable'] = true;
    
                    $txRow['tds_section'] = $tdsSection;
    
                    $txRow['tds_rate_percent'] =
                        $tdsRatePercent;
    
                    $txRow['tds_amount_usd'] =
                        $withdrawalTax['tds_usd'];
    
                    $txRow['tds_amount_inr'] =
                        $tdsAmountInr;
    
                    $txRow['net_payable_usd'] =
                        $withdrawalTax['net_usd'];
    
                    $txRow['net_payable_inr'] =
                        $netPayableInr;
    
                    $txRow['is_estimated'] = true;
    
                    $withdrawals[] = [
                        'id' => $tx['id'],
    
                        'date' => $tx['created_at'] ?? null,
    
                        'amount_usd' => round($absAmt, 4),
    
                        'amount_inr' => $grossInr,
    
                        'tds_section' => $tdsSection,
    
                        'tds_rate_percent' =>
                            $tdsRatePercent,
    
                        'tds_amount_inr' =>
                            $tdsAmountInr,
    
                        'net_payable_inr' =>
                            $netPayableInr,
    
                        'gst_in' => $gstIn,
    
                        // allow_withdraw does not confirm bank payment.
                        'status' => 'Unconfirmed',
    
                        'allow_withdraw' =>
                            $member['allow_withdraw'] ?? null,
    
                        'status_is_verified' => false,
    
                        'remark' =>
                            $tx['description'] ?? 'Withdrawal',
    
                        'currency' => 'INR',
    
                        'is_estimated' => true,
                    ];
                }
    
                // ==================================================
                // MATCHING BONUS TRANSACTION DETAILS
                // ==================================================
    
                if ($isMatchingBonus($tx)) {
    
                    $matchingRow = [
                        'id' => $tx['id'] ?? null,
    
                        'date' => $tx['created_at'] ?? null,
    
                        'description' => $description,
    
                        'amount_usd' => round($absAmt, 4),
    
                        'amount_inr' => round(
                            $absAmt * $usdRate,
                            2
                        ),
    
                        'direction' => $isDebit
                            ? 'debit'
                            : 'credit',
    
                        'order_id' => $tx['order_no'] ?? null,
    
                        'related_member' =>
                            $tx['rel_ba_id']
                            ?? $tx['rel_member_id']
                            ?? null,
                    ];
    
                    if ($eligibleCommission) {
    
                        $matchingTax = $calculateTds(
                            $amt,
                            round($amt * $usdRate, 2)
                        );
    
                        $matchingRow['tds_rate_percent'] =
                            $tdsRatePercent;
    
                        $matchingRow['tds_amount_usd'] =
                            $matchingTax['tds_usd'];
    
                        $matchingRow['tds_amount_inr'] =
                            $matchingTax['tds_inr'];
    
                        $matchingRow['net_amount_usd'] =
                            $matchingTax['net_usd'];
    
                        $matchingRow['net_amount_inr'] =
                            $matchingTax['net_inr'];
    
                        $matchingRow['is_estimated'] = true;
                    }
    
                    $matchingbonus[] = $matchingRow;
                }
    
                $transactions[] = $txRow;
            }
    
            // ==================================================
            // 7. ACTUAL CASH WALLET BALANCE
            // ==================================================
    
            $rawCashBalance = $member['cash_bal'] ?? null;
    
            if (
                !is_numeric($rawCashBalance)
                || !is_finite((float) $rawCashBalance)
            ) {
                throw new \RuntimeException(
                    'Ignite cash wallet balance unavailable.'
                );
            }
    
            $cashUsd = round((float) $rawCashBalance, 4);
    
            $cashInr = round(
                $cashUsd * $usdRate,
                2
            );
    
            // Hypothetical estimate if the full balance is taxable
            // and no TDS has already been deducted.
            $cashTax = $calculateTds(
                $cashUsd,
                $cashInr
            );
    
            // ==================================================
            // 8. RETAIL PROFIT AND MATCHING BONUS TDS
            // ==================================================
    
            $retailGrossUsd = round($retailProfitUsd, 2);
    
            $retailGrossInr = round(
                $retailProfitUsd * $usdRate,
                2
            );
    
            $retailTax = $calculateTds(
                $retailEligibleUsd,
                $retailEligibleInr
            );
    
            $retailNetUsd = round(
                $retailGrossUsd - $retailTax['tds_usd'],
                4
            );
    
            $retailNetInr = round(
                $retailGrossInr - $retailTax['tds_inr'],
                2
            );
    
            $matchingGrossUsd = round($matchingBonusUsd, 2);
    
            $matchingGrossInr = round(
                $matchingBonusUsd * $usdRate,
                2
            );
    
            $matchingTax = $calculateTds(
                $matchingEligibleUsd,
                $matchingEligibleInr
            );
    
            $matchingNetUsd = round(
                $matchingGrossUsd - $matchingTax['tds_usd'],
                4
            );
    
            $matchingNetInr = round(
                $matchingGrossInr - $matchingTax['tds_inr'],
                2
            );
    
            // ==================================================
            // 9. COIN BALANCES
            // ==================================================
    
            // Preserve actual Ignite balances.
            $greenQty = (float) ($member['green_bal'] ?? 0);
            $yellowQty = (float) ($member['yellow_bal'] ?? 0);
            $blueQty = (float) ($member['blue_bal'] ?? 0);
    
            // Prevent negative redeemable quantities.
            $availableGreenQty = max(0, $greenQty);
    
            $greenRedeemable = floor(
                $availableGreenQty / 6
            ) * 6;
    
            $greenPending = max(
                0,
                $availableGreenQty - $greenRedeemable
            );
    
            // Negative green coin balance cannot be redeemed.
            $greenValUsd = floor(
                $availableGreenQty / 6
            ) * $greenRate;
    
            $yellowValUsd = $yellowQty * (
                $yellowQty >= 3
                    ? $yellowLargeRate
                    : $yellowSmallRate
            );
    
            $blueValUsd = $blueQty >= 4
                ? $blueQty * $blueRate
                : 0;
    
            // ==================================================
            // 10. NEXT TRANSACTION CURSOR
            // ==================================================
    
            $nextAfterId = null;
    
            if ($hasMore && !empty($rawTxs)) {
    
                $lastTransaction = end($rawTxs);
    
                $nextAfterId = (int) (
                    $lastTransaction['id'] ?? 0
                );
            }
    
            // ==================================================
            // 11. FINAL RESPONSE
            // EXISTING FRONTEND KEYS PRESERVED
            // ==================================================
    
            return response()->json([
                'success' => true,
    
                'currency' => [
                    'base' => 'USD',
                    'display' => 'INR',
                    'exchange_rate' => $usdRate,
                ],
    
                'tds' => [
                    'gst_in' => $gstIn,
    
                    'pan_verified' => $panVerified,
    
                    'has_pan' => $hasPan,
    
                    'section' => $tdsSection,
    
                    'applied_rate' => $tdsRatePercent,
    
                    'reason' => $hasPan
                        ? 'PAN available'
                        : 'PAN not available',
    
                    'action_hint' => $hasPan
                        ? null
                        : 'Update your PAN to reduce TDS from 20% to 2%',
    
                    'is_estimated' => true,
                ],
    
                'data' => [
    
                    'balances' => [
    
                        // ==========================================
                        // ACTUAL CASH WALLET - UNCHANGED
                        // ==========================================
    
                        'cash_bal_usd' => $cashUsd,
                        'cash_bal_inr' => $cashInr,
    
                        'cash_bal_display_currency' => 'INR',
    
                        // Original gross wallet amount.
                        'cash_bal_gross_usd' => $cashUsd,
                        'cash_bal_gross_inr' => $cashInr,
    
                        // Estimated deduction only.
                        'cash_bal_estimated_tds_usd' =>
                            $cashTax['tds_usd'],
    
                        'cash_bal_estimated_tds_inr' =>
                            $cashTax['tds_inr'],
    
                        'cash_bal_estimated_net_usd' =>
                            $cashTax['net_usd'],
    
                        'cash_bal_estimated_net_inr' =>
                            $cashTax['net_inr'],
    
                        'cash_bal_estimate_basis' =>
                            'assumes_full_wallet_is_taxable_and_tds_not_already_deducted',
    
                        'cash_bal_is_estimated' => true,
    
                        // ==========================================
                        // RETAIL PROFIT - EXISTING GROSS KEYS
                        // ==========================================
    
                        'retail_profit_usd' =>
                            $retailGrossUsd,
    
                        'retail_profit_inr' =>
                            $retailGrossInr,
    
                        'retail_profit_gross_usd' =>
                            $retailGrossUsd,
    
                        'retail_profit_gross_inr' =>
                            $retailGrossInr,
    
                        'retail_profit_tds_usd' =>
                            $retailTax['tds_usd'],
    
                        'retail_profit_tds_inr' =>
                            $retailTax['tds_inr'],
    
                        'retail_profit_net_usd' =>
                            $retailNetUsd,
    
                        'retail_profit_net_inr' =>
                            $retailNetInr,
    
                        // ==========================================
                        // MATCHING BONUS - EXISTING GROSS KEYS
                        // ==========================================
    
                        'matching_bonus_usd' =>
                            $matchingGrossUsd,
    
                        'matching_bonus_inr' =>
                            $matchingGrossInr,
    
                        'matching_bonus_gross_usd' =>
                            $matchingGrossUsd,
    
                        'matching_bonus_gross_inr' =>
                            $matchingGrossInr,
    
                        'matching_bonus_tds_usd' =>
                            $matchingTax['tds_usd'],
    
                        'matching_bonus_tds_inr' =>
                            $matchingTax['tds_inr'],
    
                        'matching_bonus_net_usd' =>
                            $matchingNetUsd,
    
                        'matching_bonus_net_inr' =>
                            $matchingNetInr,
    
                        // ==========================================
                        // COINS - ACTUAL BALANCES PRESERVED
                        // ==========================================
    
                        'green_bal' => $greenQty,
    
                        'green_bal_redeemable' =>
                            $greenRedeemable,
    
                        'green_bal_pending' =>
                            $greenPending,
    
                        'yellow_bal' => $yellowQty,
    
                        'blue_bal' => $blueQty,
    
                        'green_value_usd' =>
                            round($greenValUsd, 2),
    
                        'yellow_value_usd' =>
                            round($yellowValUsd, 2),
    
                        'blue_value_usd' =>
                            round($blueValUsd, 2),
    
                        'green_value_inr' =>
                            round($greenValUsd * $usdRate, 2),
    
                        'yellow_value_inr' =>
                            round($yellowValUsd * $usdRate, 2),
    
                        'blue_value_inr' =>
                            round($blueValUsd * $usdRate, 2),
    
                        'green_balance_requires_reconciliation' =>
                            $greenQty < 0,
    
                        'exchange_rate' => $usdRate,
                    ],
    
                    // Existing transaction response.
                    'transactions' => $transactions,
    
                    'has_more_transactions' => $hasMore,
    
                    'withdrawals' => $withdrawals,
    
                    // Additional pagination information.
                    'pagination' => [
                        'after_id' => $requestedAfterId,
    
                        'limit' => $requestedLimit,
    
                        'returned_records' =>
                            count($transactions),
    
                        'total_records' =>
                            $totalTransactionCount,
    
                        'has_more' => $hasMore,
    
                        'next_after_id' => $nextAfterId,
    
                        'totals_complete' => $scanComplete,
                    ],
    
                    // ==========================================
                    // MATCHING BONUS SECTION
                    // ==========================================
    
                    'matching_bonus' => [
                        'total_usd' => $matchingGrossUsd,
    
                        'total_inr' => $matchingGrossInr,
    
                        'count' => count($matchingbonus),
    
                        'total_count' => $matchingTotalCount,
    
                        'rows' => $matchingbonus,
    
                        'gross_usd' => $matchingGrossUsd,
    
                        'gross_inr' => $matchingGrossInr,
    
                        'tds_usd' => $matchingTax['tds_usd'],
    
                        'tds_inr' => $matchingTax['tds_inr'],
    
                        'net_usd' => $matchingNetUsd,
    
                        'net_inr' => $matchingNetInr,
    
                        'is_estimated' => true,
                    ],
                ]
            ]);
    
        } catch (\Throwable $e) {
    
            Log::error('Ignite wallet details failed', [
                'user_id' => $user->id,
                'ba_id' => $baId,
                'error' => $e->getMessage(),
            ]);
    
            return response()->json([
                'success' => false,
                'message' => 'Unable to fetch complete wallet details. Please try again.',
            ], 503);
        }
    }

    public function checkAccount(Request $request)
    {
        // Check Customer Cookie
        $customer = $this->getAuthenticatedUser(
            $request->cookie('ik_customer_token'),
            'customer'
        );

        // Check Distributor Cookie
        $distributor = $this->getAuthenticatedUser(
            $request->cookie('ik_distributor_token'),
            'distributor'
        );

        return response()->json([
            'success' => true,

            'customer_login' => $customer !== null,
            'distributor_login' => $distributor !== null,

            'customer_full_name' => $customer
                ? $this->getFullName($customer)
                : null,

            'distributor_full_name' => $distributor
                ? $this->getFullName($distributor)
                : null,
        ]);
    }

    private function getAuthenticatedUser(
        ?string $plainToken,
        string $accountType
    ) {
        if (!$plainToken) {
            return null;
        }

        $accessToken = PersonalAccessToken::findToken($plainToken);

        if (!$accessToken) {
            return null;
        }

        // Check token expiry
        if (
            $accessToken->expires_at &&
            $accessToken->expires_at->isPast()
        ) {
            return null;
        }

        $user = $accessToken->tokenable;

        // Ensure correct account type
        if (
            !$user ||
            !($user instanceof User) ||
            $user->account_type !== $accountType
        ) {
            return null;
        }

        return $user;
    }

    private function getFullName($user): string
    {
        if (!empty($user->full_name)) {
            return $user->full_name;
        }

        return trim(
            ($user->first_name ?? '') . ' ' .
                ($user->last_name ?? '')
        );
    }
}
