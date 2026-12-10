<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PayoutRun;
use App\Models\PayoutEntry;
use App\Services\Commission\CommissionServiceInterface;
use Illuminate\Http\Request;
use App\Notifications\PayoutReleasedNotification;
use Illuminate\Support\Facades\Response;
use App\Models\User;
use App\Sdks\Partner\IgniteClient;
use App\Sdks\Partner\ResultCode;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class PayoutController extends Controller
{
    protected CommissionServiceInterface $commissionService;

    public function __construct(CommissionServiceInterface $commissionService)
    {
        $this->commissionService = $commissionService;
    }

    // List all payout runs
    public function index()
    {
        $runs = PayoutRun::with('creator')->orderBy('created_at', 'desc')->get();
        return response()->json(['success' => true, 'data' => $runs]);
    }

    // View a specific run
    public function show($id)
    {
        $run = PayoutRun::with(['entries.distributor', 'creator'])->findOrFail($id);
        return response()->json(['success' => true, 'data' => $run]);
    }

    // Create a new payout run
    public function store(Request $request)
    {
        $request->validate(['period' => 'required|string|max:7']);

        $data = $this->commissionService->getPayoutRunData($request->period);

        $run = PayoutRun::create([
            'period' => $data['period'],
            'status' => 'pending',
            'total_gross' => $data['total_gross'],
            'total_tds' => $data['total_tds'],
            'total_net' => $data['total_net'],
            'created_by' => auth()->id(),
        ]);

        foreach ($data['entries'] as $entry) {
            PayoutEntry::create([
                'payout_run_id' => $run->id,
                'distributor_id' => $entry['distributor_id'],
                'gross_commission' => $entry['gross_commission'],
                'tds' => $entry['tds'],
                'net_payable' => $entry['net_payable'],
                'status' => 'pending',
            ]);
        }

        return response()->json(['success' => true, 'data' => $run->load('entries')]);
    }



    // Release a payout run (only pending entries)
    public function release($id)
    {
        $run = PayoutRun::with('entries')->findOrFail($id);

        if ($run->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Run already released'], 400);
        }

        // Update only pending entries (skip held)
        PayoutEntry::where('payout_run_id', $run->id)
            ->where('status', 'pending')
            ->update(['status' => 'released']);

        // Update run status only if all entries are released (no pending/held)
        $remaining = PayoutEntry::where('payout_run_id', $run->id)
            ->whereIn('status', ['pending', 'held'])
            ->count();

        if ($remaining === 0) {
            $run->update([
                'status' => 'released',
                'released_at' => now(),
            ]);
        } else {
            // If some entries are still pending/held, keep run as pending
            // Admin can release again after resolving held entries
            $run->update(['status' => 'pending']);
        }

        return response()->json(['success' => true, 'data' => $run]);
    }

    // Hold/Unhold a specific payout entry
    public function holdEntry(Request $request, $entryId)
    {
        $entry = PayoutEntry::with('payoutRun')->findOrFail($entryId);

        // Cannot hold if run is already released
        if ($entry->payoutRun->status === 'released') {
            return response()->json(['success' => false, 'message' => 'Run already released'], 400);
        }

        $request->validate(['reason' => 'nullable|string|max:255']);

        if ($entry->status === 'pending') {
            $entry->update([
                'status' => 'held',
                'held_reason' => $request->reason ?? 'No reason provided',
            ]);
            $message = 'Entry held successfully';
        } elseif ($entry->status === 'held') {
            $entry->update([
                'status' => 'pending',
                'held_reason' => null,
            ]);
            $message = 'Hold removed, entry back to pending';
        } else {
            return response()->json(['success' => false, 'message' => 'Entry cannot be held (already released)'], 400);
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $entry]);
    }

    // Export payout run as CSV
    public function export($id)
    {
        $run = PayoutRun::with(['entries.distributor'])->findOrFail($id);
        $tdsRate = setting('tds_rate_percent', 2);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=payout-run-{$run->period}.csv",
        ];

        $callback = function () use ($run) {
            $handle = fopen('php://output', 'w');

            // Add CSV headers
            fputcsv($handle, [
                'Distributor ID',
                'Name',
                'Gross Commission',
                //'TDS (2%)',
                "TDS ({$tdsRate}%)",
                'Net Payable',
                'Status',
                'Hold Reason'
            ]);

            // Add rows
            foreach ($run->entries as $entry) {
                fputcsv($handle, [
                    $entry->distributor_id,
                    $entry->distributor->name ?? 'N/A',
                    number_format($entry->gross_commission, 2),
                    number_format($entry->tds, 2),
                    number_format($entry->net_payable, 2),
                    $entry->status,
                    $entry->held_reason ?? '',
                ]);
            }

            // Add totals row
            fputcsv($handle, []); // empty line
            fputcsv($handle, [
                'TOTALS',
                '',
                number_format($run->total_gross, 2),
                number_format($run->total_tds, 2),
                number_format($run->total_net, 2),
                '',
                ''
            ]);

            fclose($handle);
        };

        return Response::stream($callback, 200, $headers);
    }

    /**
     * Send payout notifications to all released distributors.
     */
    // public function sendNotifications($id)
    // {
    //     $run = PayoutRun::with(['entries.distributor'])->findOrFail($id);

    //     // Only released runs can send notifications
    //     if ($run->status !== 'released') {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Run must be released before sending notifications.'
    //         ], 400);
    //     }

    //     $sentCount = 0;
    //     $errors = [];

    //     foreach ($run->entries as $entry) {
    //         // Only send to released entries that have a distributor
    //         if ($entry->status === 'released' && $entry->distributor) {
    //             try {
    //                 $entry->distributor->notify(new PayoutReleasedNotification($run, [
    //                     'gross_commission' => $entry->gross_commission,
    //                     'tds' => $entry->tds,
    //                     'net_payable' => $entry->net_payable,
    //                 ]));
    //                 $sentCount++;
    //             } catch (\Exception $e) {
    //                 $errors[] = "Distributor ID {$entry->distributor_id}: " . $e->getMessage();
    //             }
    //         }
    //     }

    //     return response()->json([
    //         'success' => true,
    //         'message' => "Notifications sent to {$sentCount} distributors.",
    //         'data' => [
    //             'sent' => $sentCount,
    //             'errors' => $errors,
    //             'total_entries' => $run->entries->count(),
    //         ]
    //     ]);
    // }

    public function sendNotifications($id)
    {
        $run = PayoutRun::with(['entries.distributor'])->findOrFail($id);

        if ($run->status !== 'released') {
            return response()->json([
                'success' => false,
                'message' => 'Run must be released before sending notifications.'
            ], 400);
        }

        $sentCount = 0;
        $skippedCount = 0;
        $errors = [];

        foreach ($run->entries as $entry) {
            if ($entry->status !== 'released' || !$entry->distributor) {
                continue;
            }

            // Skip if email contains "markupdesigns.com"
            if (strpos($entry->distributor->email, 'markupdesigns.com') !== false) {
                $skippedCount++;
                continue;
            }

            try {
                $entry->distributor->notify(new PayoutReleasedNotification($run, [
                    'gross_commission' => $entry->gross_commission,
                    'tds' => $entry->tds,
                    'net_payable' => $entry->net_payable,
                ]));
                $sentCount++;
            } catch (\Exception $e) {
                $errors[] = "Distributor ID {$entry->distributor_id}: " . $e->getMessage();
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Notifications sent to {$sentCount} distributors (skipped {$skippedCount}).",
            'data' => [
                'sent' => $sentCount,
                'skipped' => $skippedCount,
                'errors' => $errors,
                'total_entries' => $run->entries->count(),
            ]
        ]);
    }

    // public function paymentManagement(Request $request)
    // {
    //     try {
    //         // =========================================================
    //         // 1. SEARCH & FILTER INPUTS
    //         // =========================================================
    //         $search = trim((string) $request->query('search', ''));
    //         $statusFilter = trim((string) $request->query('status', ''));

    //         // =========================================================
    //         // 2. BASE QUERY (For Listing & Stats)
    //         // =========================================================
    //         $query = Order::query()
    //             ->with([
    //                 'user:id,full_name,email,phone,account_type'
    //             ])
    //             ->whereNotNull('gateway_transaction_id');

    //         // ── Apply Status Filter ──
    //         if ($statusFilter !== '' && strtolower($statusFilter) !== 'all') {
    //             // Handling specific UI statuses. Adjust string if your DB uses different casing.
    //             $query->where('status', $statusFilter);
    //         }

    //         // ── Apply Search Filter ──
    //         if ($search !== '') {
    //             $query->where(function ($q) use ($search) {
    //                 $q->where('order_reference', 'LIKE', "%{$search}%")
    //                     ->orWhere('gateway_transaction_id', 'LIKE', "%{$search}%")
    //                     ->orWhereHas('user', function ($u) use ($search) {
    //                         $u->where('full_name', 'LIKE', "%{$search}%")
    //                             ->orWhere('email', 'LIKE', "%{$search}%")
    //                             ->orWhere('phone', 'LIKE', "%{$search}%");
    //                     });
    //             });
    //         }

    //         // =========================================================
    //         // 3. CALCULATE STATS (Before Pagination/Get)
    //         // =========================================================
    //         // Clone the query so filters apply to stats without affecting the main query
    //         $statsQuery = clone $query;

    //         $stats = [
    //             'total_payments'     => (clone $statsQuery)->count(),
    //             'confirmed_payments' => (clone $statsQuery)->where('status', 'confirmed')->count(),
    //             'delivered_payments'   => (clone $statsQuery)->where('status', 'delivered')->count(),
    //             'total_amount'       => (float) (clone $statsQuery)->sum('amount_paid'),
    //         ];

    //         // =========================================================
    //         // 4. FETCH DATA
    //         // =========================================================
    //         // NOTE: Added pagination concept here. If you want all records at once,
    //         // you can replace `paginate($perPage)` with `get()` and remove the pagination block in response.
    //         $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

    //         $payments = $query->select([
    //             'id',
    //             'user_id',
    //             'order_reference',
    //             'gateway_transaction_id',
    //             'amount_paid',
    //             'status',
    //             'payment_gateway',
    //             'created_at',
    //         ])
    //             ->orderByDesc('created_at')
    //             ->paginate($perPage);

    //         // =========================================================
    //         // 5. FORMAT DATA
    //         // =========================================================
    //         $formattedData = $payments->getCollection()->map(function ($payment) {
    //             return [
    //                 'order_reference'        => $payment->order_reference,
    //                 'gateway_transaction_id' => $payment->gateway_transaction_id,
    //                 'amount_paid'            => (float) $payment->amount_paid,
    //                 'status'                 => $payment->status,
    //                 'payment_gateway'        => $payment->payment_gateway,
    //                 'created_at'             => $payment->created_at,

    //                 'full_name'              => $payment->user?->full_name,
    //                 'email'                  => $payment->user?->email,
    //                 'phone'                  => $payment->user?->phone,
    //                 'account_type'           => $payment->user?->account_type,
    //             ];
    //         });

    //         // =========================================================
    //         // 6. RESPONSE
    //         // =========================================================
    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Payment records fetched successfully.',

    //             // Top Cards Data
    //             'stats' => [
    //                 'total_payments' => [
    //                     'label' => 'Total Payments',
    //                     'value' => $stats['total_payments'],
    //                     'sub'   => 'All loaded payment records'
    //                 ],
    //                 'confirmed_payments' => [
    //                     'label' => 'Confirmed Payments',
    //                     'value' => $stats['confirmed_payments'],
    //                     'sub'   => 'Successfully confirmed'
    //                 ],
    //                 'pending_payments' => [
    //                     'label' => 'Pending Payments',
    //                     'value' => $stats['pending_payments'],
    //                     'sub'   => 'Currently pending'
    //                 ],
    //                 'total_amount' => [
    //                     'label' => 'Total Amount',
    //                     'value' => $stats['total_amount'],
    //                     'sub'   => 'Across loaded payment records'
    //                 ]
    //             ],

    //             'data' => $formattedData,

    //             'pagination' => [
    //                 'current_page' => $payments->currentPage(),
    //                 'per_page'     => $payments->perPage(),
    //                 'total'        => $payments->total(),
    //                 'last_page'    => $payments->lastPage(),
    //                 'from'         => $payments->firstItem(),
    //                 'to'           => $payments->lastItem(),
    //             ]
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to fetch payment records.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function paymentManagement(Request $request)
    {
        try {
            // =========================================================
            // 1. SEARCH & FILTER INPUTS
            // =========================================================
            $search = trim((string) $request->query('search', ''));
            $statusFilter = trim((string) $request->query('status', ''));

            // =========================================================
            // 2. BASE QUERY (For Listing & Stats)
            // =========================================================
            $query = Order::query()
                ->with([
                    'user:id,full_name,email,phone,account_type'
                ])
                ->whereNotNull('gateway_transaction_id');

            // ── Apply Status Filter ──
            if ($statusFilter !== '' && strtolower($statusFilter) !== 'all') {
                // Handling specific UI statuses. Adjust string if your DB uses different casing.
                $query->where('status', $statusFilter);
            }

            // ── Apply Search Filter ──
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('order_reference', 'LIKE', "%{$search}%")
                        ->orWhere('gateway_transaction_id', 'LIKE', "%{$search}%")
                        ->orWhereHas('user', function ($u) use ($search) {
                            $u->where('full_name', 'LIKE', "%{$search}%")
                                ->orWhere('email', 'LIKE', "%{$search}%")
                                ->orWhere('phone', 'LIKE', "%{$search}%");
                        });
                });
            }

            // =========================================================
            // 3. CALCULATE STATS (Before Pagination/Get)
            // =========================================================
            // Clone the query so filters apply to stats without affecting the main query
            $statsQuery = clone $query;

            $stats = [
                'total_payments'     => (clone $statsQuery)->count(),
                'confirmed_payments' => (clone $statsQuery)->where('status', 'confirmed')->count(),
                'delivered_payments'   => (clone $statsQuery)->where('status', 'delivered')->count(),
                'total_amount'       => (float) (clone $statsQuery)->sum('amount_paid'),
            ];

            // =========================================================
            // 4. FETCH DATA
            // =========================================================
            // NOTE: Added pagination concept here. If you want all records at once,
            // you can replace `paginate($perPage)` with `get()` and remove the pagination block in response.
            $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

            $payments = $query->select([
                'id',
                'user_id',
                'order_reference',
                'gateway_transaction_id',
                'amount_paid',
                'status',
                'payment_gateway',
                'created_at',
            ])
                ->orderByDesc('created_at')
                ->paginate($perPage);

            // =========================================================
            // 5. FORMAT DATA
            // =========================================================
            $formattedData = $payments->getCollection()->map(function ($payment) {
                return [
                    'order_reference'        => $payment->order_reference,
                    'gateway_transaction_id' => $payment->gateway_transaction_id,
                    'amount_paid'            => (float) $payment->amount_paid,
                    'status'                 => $payment->status,
                    'payment_gateway'        => $payment->payment_gateway,
                    'created_at'             => $payment->created_at,

                    'full_name'              => $payment->user?->full_name,
                    'email'                  => $payment->user?->email,
                    'phone'                  => $payment->user?->phone,
                    'account_type'           => $payment->user?->account_type,
                ];
            });

            // =========================================================
            // 6. RESPONSE
            // =========================================================
            return response()->json([
                'success' => true,
                'message' => 'Payment records fetched successfully.',

                // Top Cards Data
                'stats' => [
                    'total_payments' => [
                        'label' => 'Total Payments',
                        'value' => $stats['total_payments'],
                        'sub'   => 'All loaded payment records'
                    ],
                    'confirmed_payments' => [
                        'label' => 'Confirmed Payments',
                        'value' => $stats['confirmed_payments'],
                        'sub'   => 'Successfully confirmed'
                    ],
                    'delivered_payments' => [
                        'label' => 'Completed Payments',
                        'value' => $stats['delivered_payments'],
                        'sub'   => 'Currently pending'
                    ],
                    'total_amount' => [
                        'label' => 'Total Amount',
                        'value' => $stats['total_amount'],
                        'sub'   => 'Across loaded payment records'
                    ]
                ],

                'data' => $formattedData,

                'pagination' => [
                    'current_page' => $payments->currentPage(),
                    'per_page'     => $payments->perPage(),
                    'total'        => $payments->total(),
                    'last_page'    => $payments->lastPage(),
                    'from'         => $payments->firstItem(),
                    'to'           => $payments->lastItem(),
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch payment records.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Hold a member's weekly commission withdrawal.
     * Ignite's Saturday run skips this member until released.
     */
    public function holdWithdraw(Request $request, int $userId)
    {
        return $this->toggleWithdraw($userId, false);
    }

    /**
     * Release a member's weekly commission withdrawal.
     */
    public function releaseWithdraw(Request $request, int $userId)
    {
        return $this->toggleWithdraw($userId, true);
    }

    /**
     * Shared helper — call Ignite setAllowWithdraw.
     */
    protected function toggleWithdraw(int $userId, bool $allow)
    {
        $user = User::findOrFail($userId);

        if (empty($user->distributor_id)) {
            return response()->json([
                'success' => false,
                'message' => 'This user is not registered on Ignite.',
            ], 422);
        }

        try {
            $response = app(IgniteClient::class)->setAllowWithdraw(
                $user->distributor_id,
                $allow
            );
        } catch (\Throwable $e) {
            Log::error('Ignite setAllowWithdraw threw', [
                'user_id' => $userId,
                'ba_id'   => $user->distributor_id,
                'allow'   => $allow,
                'error'   => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Ignite unreachable. Please try again.',
            ], 503);
        }

        $code = $response['code'] ?? null;

        // NETWORK_BUSY = Saturday payout run → retry 30s
        if ($code === 5013) {
            return response()->json([
                'success' => false,
                'message' => 'Saturday payout run in progress. Please retry in 30 seconds.',
                'code'    => 5013,
            ], 429);
        }

        if ($code !== ResultCode::OK->value) {
            return response()->json([
                'success' => false,
                'message' => $response['msg'] ?? 'Ignite refused the change.',
                'code'    => $code,
            ], 422);
        }

        // Invalidate member cache so dashboard reflects new allow_withdraw
        Cache::forget("ignite_member_{$user->distributor_id}");

        Log::info('Ignite withdraw toggle', [
            'user_id' => $userId,
            'ba_id'   => $user->distributor_id,
            'allow'   => $allow,
        ]);

        return response()->json([
            'success'         => true,
            'message'         => $allow
                ? 'Withdrawal released. Ignite will pay this member next Saturday.'
                : 'Withdrawal held. Ignite will skip this member until released.',
            'data'            => $response['data'] ?? null,
            'allow_withdraw'  => $allow,
        ]);
    }
}
