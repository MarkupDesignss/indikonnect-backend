<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Sdks\Partner\IgniteClient;
use App\Sdks\Partner\ResultCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class FinanceCommissionExportController extends Controller
{
    protected IgniteClient $ignite;

    public function __construct(IgniteClient $ignite)
    {
        $this->ignite = $ignite;
    }

    // ============================================================
    // REPORT #1: Commission Sheet Download (TDS sheet)
    // ============================================================
    /**
     * GET /api/finance/commission-export?week=42&year=2026
     *
     * TIP: Use week=0 to see the full Ignite Sales Calendar for debugging
     */

    // The download endpoint paginates commission earners, not the input BA list.
    // Only aggregate amounts/statuses are cached; profile and bank data are read at response time.
    private const COMMISSION_INDEX_TTL = 604800; // 7 days; refresh explicitly when needed
    private const COMMISSION_MISSING = 'Ignite pointTxs failed (HTTP 400, code 3001).';

    private function commissionRules(): array
    {
        return [
            'ba_id' => 'nullable|string|max:100',
            'week' => 'nullable|integer|min:0|max:53|required_with:year',
            'year' => 'nullable|integer|min:2020|max:2100|required_with:week',
            'from_date' => 'nullable|date_format:Y-m-d|required_with:to_date',
            'to_date' => 'nullable|date_format:Y-m-d|required_with:from_date|after_or_equal:from_date',
            'page' => 'nullable|integer|min:1|max:1000000',
            'per_page' => 'nullable|integer|min:1|max:100',
            'purchase_not_page' => 'nullable|integer|min:1|max:1000000',
            'purchase_not_per_page' => 'nullable|integer|min:1|max:100',
            'require_complete' => 'nullable|boolean',
            'refresh' => 'nullable|boolean',
            'snapshot_id' => 'nullable|uuid',
        ];
    }

    public function download(Request $request)
    {
        $request->validate($this->commissionRules());
        try {
            if ($request->filled('week') && (int) $request->week === 0) {
                if ($request->filled('from_date')) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['week' => 'week=0 is for calendar diagnostics only.']);
                }
                $calendar = $this->commissionCalendar((int) $request->year);
                foreach ($calendar['months'] as &$month) {
                    foreach ($month['weeks'] as &$w) {
                        if (!empty($w['start_at'])) {
                            $d = Carbon::parse($w['start_at'], 'Asia/Hong_Kong')->setTimezone('Asia/Kolkata');
                            $w['start_at'] = $d->toDateTimeString();
                            $w['start_date'] = $d->toDateString();
                        }
                        if (!empty($w['end_at'])) {
                            $d = Carbon::parse($w['end_at'], 'Asia/Hong_Kong')->setTimezone('Asia/Kolkata')->subMicrosecond();
                            $w['end_at'] = $d->toDateTimeString();
                            $w['end_date'] = $d->toDateString();
                        }
                    }
                    unset($w);
                    if (!empty($month['weeks'])) {
                        $first = reset($month['weeks']);
                        $last = end($month['weeks']);
                        $month['start_date'] = $first['start_date'] ?? null;
                        $month['end_date'] = $last['end_date'] ?? null;
                    }
                }
                unset($month);
                return response()->json(['success' => true, 'message' => 'Full Ignite Sales Calendar (IST)', 'calendar' => $calendar]);
            }

            $ctx = $this->commissionContext($request);
            if ($request->filled('snapshot_id') && $request->boolean('refresh')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['refresh' => 'Refresh cannot be combined with snapshot_id.']);
            }
            if ($request->boolean('require_complete') && $ctx['end']->gte(now('Asia/Kolkata'))) {
                return response()->json([
                    'success' => false, 'report_complete' => false, 'payout_ready' => false,
                    'report_status' => $ctx['start']->gt(now('Asia/Kolkata')) ? 'future_period' : 'period_open',
                    'message' => 'The requested period has not ended. Final report is not available.',
                    'data' => [], 'purchase_not' => [], 'failed' => [],
                ], 409);
            }
            $store = Cache::store('file');
            if ($request->filled('snapshot_id')) {
                $state = $store->get($ctx['key'] . ':snapshot:' . $request->input('snapshot_id'));
                if (!is_array($state)) {
                    return response()->json(['success' => false, 'report_complete' => false, 'message' => 'Snapshot expired or does not match these filters. Reload page 1.'], 409);
                }
            } elseif ($ctx['start']->gt(now('Asia/Kolkata'))) {
                return response()->json($this->commissionPending($ctx, null, 'future_period', 'The requested period has not started.'));
            } elseif ($ctx['filters']['week'] !== null && $ctx['ba'] === null && !$ctx['filters']['from_date']) {
                // Bulk weekly requests are read-only. The scheduled command prepares them.
                if ($request->boolean('refresh')) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['refresh' => 'Refresh bulk weekly reports using the backend ignite:sync-commission command.']);
                }
                $state = $store->get($ctx['key']);
                if (($state['status'] ?? null) !== 'complete') {
                    $publishedId = $store->get($ctx['key'] . ':published');
                    $published = is_string($publishedId) ? $store->get($ctx['key'] . ':snapshot:' . $publishedId) : null;
                    if (($published['status'] ?? null) === 'complete') {
                        $published['refresh_progress'] = [
                            'scanned' => count($state['records'] ?? []),
                            'total_distributors' => $state['total'] ?? null,
                            'phase' => $state['phase'] ?? null,
                        ];
                        $state = $published;
                    }
                }
            } else {
                // Preserve existing on-demand BA and custom-range diagnostics.
                $state = $this->advanceCommissionIndex($ctx, $request->boolean('refresh'));
            }
            if (!$state || $state['status'] !== 'complete') {
                // Open weekly reports may display provisional, already scanned rows.
                // Closed periods and final-report requests retain the existing guard.
                $allowPartial = $state
                    && ($state['status'] ?? null) === 'building'
                    && !empty($state['records'])
                    && $ctx['filters']['week'] !== null
                    && $ctx['ba'] === null
                    && !$ctx['filters']['from_date']
                    && $ctx['settlement'] === 'open'
                    && !$request->boolean('require_complete');

                if (!$allowPartial) {
                    return response()->json($this->commissionPending($ctx, $state, 'building', 'Commission index is not ready. The backend scheduler or CLI must prepare the weekly report.'), 202, ['Retry-After' => '30']);
                }

                // Pin an immutable provisional view for consistent pagination.
                // Never overwrite the running index or the published final snapshot.
                if (!$request->filled('snapshot_id')) {
                    $state['building_snapshot_id'] = $state['snapshot_id'];
                    $state['snapshot_id'] = (string) \Illuminate\Support\Str::uuid();
                    if (!$store->put($ctx['key'] . ':snapshot:' . $state['snapshot_id'], $state, 900)) {
                        throw new \RuntimeException('Cannot persist provisional commission view.');
                    }
                }
            }
            return $this->commissionIndexResponse($ctx, $state, $request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('Commission index unavailable', ['exception' => get_class($e)]);
            return response()->json([
                'success' => false, 'report_complete' => false, 'payout_ready' => false,
                'report_status' => 'unavailable', 'message' => 'Commission report temporarily unavailable. Retry or check application logs.',
                'data' => [], 'purchase_not' => [], 'failed' => [],
            ], 503);
        }
    }

    /** CLI only. Same filters/cache as download; no new route, queue or database migration. */
    public function warmCommissionReport(array $filters, int $maxBatches = 20, bool $refresh = false): array
    {
        if (!app()->runningInConsole()) {
            throw new \RuntimeException('Console only.');
        }
        validator($filters, $this->commissionRules())->validate();
        $ctx = $this->commissionContext(Request::create('/', 'GET', $filters));
        if ($ctx['start']->gt(now('Asia/Kolkata'))) {
            return ['report_status' => 'future_period'];
        }
        $state = null;
        for ($i = 0; $i < max(1, min(1000, $maxBatches)); $i++) {
            $state = $this->advanceCommissionIndex($ctx, $refresh && $i === 0);
            if (!$state || $state['status'] === 'complete') break;
        }
        return $this->commissionPending($ctx, $state, $state['status'] ?? 'building', 'Index warm-up progress.');
    }

    /** Determine the two most recently started Ignite sales weeks using actual HK boundaries. */
    public function scheduledCommissionWeeks(): array
    {
        if (!app()->runningInConsole()) throw new \RuntimeException('Console only.');
        $now = now('Asia/Hong_Kong');
        $eligible = [];
        foreach ([$now->year, $now->year - 1] as $year) {
            foreach ($this->commissionCalendar($year)['months'] as $month) {
                foreach ($month['weeks'] ?? [] as $week) {
                    if (empty($week['start_at']) || empty($week['end_at']) || empty($week['week_no'])) continue;
                    $start = Carbon::parse($week['start_at'], 'Asia/Hong_Kong');
                    $end = Carbon::parse($week['end_at'], 'Asia/Hong_Kong');
                    if ($start->lte($now) && $end->gt($start)) {
                        $y = (int) ($week['year'] ?? $year);
                        $w = (int) $week['week_no'];
                        $eligible[$y . ':' . $w] = ['year' => $y, 'week' => $w, 'start' => $start];
                    }
                }
            }
            if (count($eligible) >= 2) break;
        }
        if (!$eligible) throw new \RuntimeException('No started sales weeks in Ignite calendar.');
        usort($eligible, fn($a, $b) => $b['start'] <=> $a['start']);
        return array_map(fn($w) => ['year' => $w['year'], 'week' => $w['week']], array_slice($eligible, 0, 2));
    }

    /** Resume an in-progress index; refresh completed snapshots only when necessary. */
    // public function syncWeeklyCommission(int $year, int $week, int $batches = 3, bool $force = false): array
    // {
    //     if (!app()->runningInConsole()) throw new \RuntimeException('Console only.');
    //     $filters = ['year' => $year, 'week' => $week];
    //     validator($filters, $this->commissionRules())->validate();
    //     $ctx = $this->commissionContext(Request::create('/', 'GET', $filters));
    //     $state = Cache::store('file')->get($ctx['key']);
    //     $refresh = false;
    //     if (($state['status'] ?? null) === 'complete') {
    //         $now = now('Asia/Kolkata');
    //         $started = Carbon::parse($state['started_at'], 'Asia/Kolkata');
    //         $finished = Carbon::parse($state['completed_at'] ?? $state['started_at'], 'Asia/Kolkata');
    //         $closed = $ctx['end']->lt($now);
    //         $errors = count(array_filter($state['records'] ?? [], fn($r) => !in_array($r['status'], ['available', 'no_commission'], true)));
    //         $refresh = $force
    //             || (!$closed && $finished->lte($now->copy()->subHour()))
    //             || ($closed && $started->lte($ctx['end']))
    //             || ($closed && $ctx['settlement'] === 'exports_published' && ($state['settlement_at_start'] ?? null) !== 'exports_published')
    //             || ($closed && $errors > 0 && $finished->lte($now->copy()->subDay()));
    //     }
    //     return $this->warmCommissionReport($filters, $batches, $refresh);
    // }
    
     public function syncWeeklyCommission(
        int $year,
        int $week,
        int $batches = 3,
        bool $force = false
    ): array {
        if (!app()->runningInConsole()) {
            throw new \RuntimeException('Console only.');
        }
    
        $filters = [
            'year' => $year,
            'week' => $week,
        ];
    
        validator(
            $filters,
            $this->commissionRules()
        )->validate();
    
        $ctx = $this->commissionContext(
            Request::create('/', 'GET', $filters)
        );
    
        $state = Cache::store('file')->get($ctx['key']);
    
        // FIX: Allow explicit refresh of incomplete snapshots.
        $refresh = $force;
    
        if (($state['status'] ?? null) === 'complete') {
    
            $now = now('Asia/Kolkata');
    
            $started = Carbon::parse(
                $state['started_at'],
                'Asia/Kolkata'
            );
    
            $finished = Carbon::parse(
                $state['completed_at'] ?? $state['started_at'],
                'Asia/Kolkata'
            );
    
            $closed = $ctx['end']->lt($now);
    
            $errors = count(array_filter(
                $state['records'] ?? [],
                fn ($r) => !in_array(
                    $r['status'],
                    ['available', 'no_commission'],
                    true
                )
            ));
    
            $refresh = $force
    
                // Refresh ongoing week snapshots.
                || (
                    !$closed
                    && $finished->lte($now->copy()->subHour())
                )
    
                // Refresh snapshots created before period closure.
                || (
                    $closed
                    && $started->lte($ctx['end'])
                )
    
                // Refresh after Ignite publishes settlement exports.
                || (
                    $closed
                    && $ctx['settlement'] === 'exports_published'
                    && ($state['settlement_at_start'] ?? null)
                        !== 'exports_published'
                )
    
                // Retry unresolved records in closed periods.
                || (
                    $closed
                    && $errors > 0
                    && $finished->lte($now->copy()->subDay())
                );
        }
    
        return $this->warmCommissionReport(
            $filters,
            $batches,
            $refresh
        );
    }

    private function commissionCalendar(int $year): array
    {
        // Avoid using the 6h/24h cache for current settlement flags.
        $r = Cache::remember('finance_commission_calendar_v3:' . $year . ':' . hash('sha256', (string) config('services.ignite.base_url') . '|' . (string) config('services.ignite.api_key')), 30, function () use ($year) {
            return $this->ignite->salesCalendar($year);
        });
        if (($r['code'] ?? null) !== ResultCode::OK->value || !is_array($r['data']['months'] ?? null)) {
            throw new \RuntimeException('Ignite calendar unavailable.');
        }
        return $r['data'];
    }

    private function commissionContext(Request $request): array
    {
        $periods = [];
        $week = $request->filled('week') ? (int) $request->week : null;
        $year = $request->filled('year') ? (int) $request->year : null;
        $now = now('Asia/Kolkata');
        $settlement = 'not_applicable';
        $calendarSettled = null;
        if ($week !== null && $year !== null) {
            $w = collect($this->commissionCalendar($year)['months'])->flatMap(fn($m) => $m['weeks'] ?? [])->firstWhere('week_no', $week);
            if ($week === 0 || !$w) {
                throw \Illuminate\Validation\ValidationException::withMessages(['week' => 'Requested week not found in Ignite sales calendar.']);
            }
            if (empty($w['start_at']) || empty($w['end_at'])) throw new \RuntimeException('Missing exact Ignite week boundaries.');
            $start = Carbon::parse($w['start_at'], 'Asia/Hong_Kong')->setTimezone('Asia/Kolkata');
            $end = Carbon::parse($w['end_at'], 'Asia/Hong_Kong')->setTimezone('Asia/Kolkata')->subMicrosecond();
            if ($end->lt($start)) throw new \RuntimeException('Invalid Ignite calendar boundaries.');
            $calendarSettled = ($w['is_settled'] ?? false) === true;
            $settlement = $start->gt($now) ? 'future' : ($end->gte($now) ? 'open' : 'awaiting_settlement');
            if ($end->lt($now) && $calendarSettled) {
                // The calendar may report settled prematurely; confirm published weekly export metadata.
                // Missing/unavailable exports never block the earned-commission data itself.
                $settlement = $this->commissionExportsPublished($year, $week) ? 'exports_published' : 'awaiting_exports';
            }
            $periods[] = ['type' => 'week', 'label' => "W{$week}-{$year}", 'start' => $start, 'end' => $end];
        }
        if ($request->filled('from_date') && $request->filled('to_date')) {
            $start = Carbon::parse($request->from_date, 'Asia/Kolkata')->startOfDay();
            $end = Carbon::parse($request->to_date, 'Asia/Kolkata')->endOfDay();
            if ($start->diffInDays($end) > 366) {
                throw \Illuminate\Validation\ValidationException::withMessages(['to_date' => 'Date range cannot exceed 366 days.']);
            }
            $periods[] = ['type' => 'custom_range', 'label' => $start->toDateString() . ' to ' . $end->toDateString(), 'start' => $start, 'end' => $end];
        }
        if (!$periods) throw \Illuminate\Validation\ValidationException::withMessages(['week' => 'Provide week+year and/or from_date+to_date.']);
        $ba = $request->filled('ba_id') ? strtoupper(trim((string) $request->ba_id)) : null;
        $start = collect($periods)->min(fn($p) => $p['start']);
        $end = collect($periods)->max(fn($p) => $p['end']);
        $publicPeriods = array_map(fn($p) => ['type' => $p['type'], 'label' => $p['label'], 'start' => $p['start']->toDateTimeString(), 'end' => $p['end']->toDateTimeString()], $periods);
        $filters = ['week' => $week, 'year' => $year, 'from_date' => $request->input('from_date'), 'to_date' => $request->input('to_date'), 'ba_id' => $ba];
        $key = 'finance_commission_v3:' . hash('sha256', json_encode([$filters, $publicPeriods, config('services.ignite.base_url'), hash('sha256', (string) config('services.ignite.api_key'))]));
        return compact('periods', 'publicPeriods', 'filters', 'ba', 'start', 'end', 'key', 'settlement', 'calendarSettled');
    }

    private function commissionExportsPublished(int $year, int $week): bool
    {
        try {
            $key = 'finance_commission_exports_v3:' . hash('sha256', (string) config('services.ignite.base_url') . '|' . (string) config('services.ignite.api_key'));
            $r = Cache::remember($key, 30, fn() => $this->ignite->exportList());
            if (($r['code'] ?? null) !== ResultCode::OK->value || !is_array($r['data']['files'] ?? null)) return false;
            $names = array_column($r['data']['files'], 'name');
            $prefix = sprintf('%04d_W%02d', $year, $week);
            return in_array($prefix . '_ledger.csv', $names, true) && in_array($prefix . '_wd.csv', $names, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function commissionCohort(array $ctx)
    {
        return User::query()->where('account_type', 'distributor')->whereNotNull('distributor_id')->where('distributor_id', '!=', '')
            ->when($ctx['ba'] !== null, fn($q) => $q->where('distributor_id', $ctx['ba']));
    }

    private function hasPanForTds(User $user): bool
    {
        $panNumber = trim((string) $user->complete_pan_card);
        $panHash = trim((string) $user->distributorProfile?->pan_hash);

        return ($panNumber !== '' && $panNumber !== '-')
            || ($panHash !== '' && $panHash !== '-');
    }

    private function commissionRate(): float
    {
        $rate = (float) Cache::remember('usd_to_inr_rate', 3600, fn() => \App\Models\Setting::where('group', 'exchange_rate')->where('key', 'usd_to_inr')->value('value') ?: 0);
        if (!is_finite($rate) || $rate <= 0) throw new \RuntimeException('Exchange rate not configured.');
        return $rate;
    }

    private function advanceCommissionIndex(array $ctx, bool $refresh): ?array
    {
        $store = Cache::store('file');
        $key = $ctx['key'];
        $lock = $store->lock($key . ':lock', 180);
        if (!$lock->get()) return $store->get($key);
        try {
            $state = $store->get($key);
            if ($state && $state['status'] === 'complete' && !$refresh) return $state;
            // if (!$state || ($state['status'] === 'complete' && $refresh)) {
               if (!$state || $refresh) {
                if (($state['status'] ?? null) === 'complete') {
                    // Keep the last completed snapshot readable during a refresh.
                    if (!$store->put($key . ':snapshot:' . $state['snapshot_id'], $state, self::COMMISSION_INDEX_TTL)
                        || !$store->put($key . ':published', $state['snapshot_id'], self::COMMISSION_INDEX_TTL)) {
                        throw new \RuntimeException('Cannot preserve previous commission snapshot.');
                    }
                }
                $maxId = (int) $this->commissionCohort($ctx)->max('id');
                $state = [
                    'snapshot_id' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'building',
                    'started_at' => now('Asia/Kolkata')->format('Y-m-d H:i:s.u'), 'completed_at' => null,
                    'rate' => $this->commissionRate(), 'settlement_at_start' => $ctx['settlement'], 'cursor' => 0, 'max_id' => $maxId,
                    'total' => $this->commissionCohort($ctx)->where('id', '<=', $maxId)->count(),
                    'records' => [], 'phase' => 'scan', 'retry_cursor' => 0,
                ];
                if (!$store->put($key, $state, self::COMMISSION_INDEX_TTL)) throw new \RuntimeException('Cannot persist commission index.');
            }
            $batchSize = max(1, min(100, (int) config('services.ignite.commission_index_batch', 25)));
            $cutoff = Carbon::parse($state['started_at'], 'Asia/Kolkata');
            $readEnd = $ctx['end']->lt($cutoff) ? $ctx['end'] : $cutoff;
            $retry = $state['phase'] === 'retry';
            if ($retry) {
                $ids = [];
                foreach ($state['records'] as $id => $record) {
                    if ((int) $id > $state['retry_cursor'] && $record['status'] === 'ignite_error') $ids[] = (int) $id;
                }
                sort($ids, SORT_NUMERIC);
                $ids = array_slice($ids, 0, $batchSize);
                $users = $this->commissionCohort($ctx)->with('distributorProfile')->whereIn('id', $ids)->orderBy('id')->get(['id', 'distributor_id', 'complete_pan_card']);
                foreach (array_diff($ids, $users->pluck('id')->map(fn($id) => (int) $id)->all()) as $id) {
                    $state['records'][$id]['status'] = 'identity_changed';
                    $state['records'][$id]['error'] = 'Local member no longer matches report cohort.';
                }
            } else {
                $users = $this->commissionCohort($ctx)->with('distributorProfile')->where('id', '>', $state['cursor'])->where('id', '<=', $state['max_id'])->orderBy('id')->limit($batchSize)->get(['id', 'distributor_id', 'complete_pan_card']);
            }
            if ($users->isNotEmpty()) {
                $live = $this->fetchLivePointTxs($users->pluck('distributor_id')->all(), $ctx['start'], $readEnd, 20);
                $errors = array_column($live['failed'], 'error', 'distributor_id');
                // Avoid scanning the entire cohort during a widespread upstream outage.
                $authError = array_filter($errors, fn($e) => preg_match('/HTTP (401|403),/', $e));
                $outage = array_filter($errors, fn($e) => preg_match('/HTTP (429|5[0-9]{2}),/', $e) || $e === 'Ignite request or transaction parsing failed.' || $e === 'Ignite batch time budget exceeded.');
                if ($authError || (!$retry && !$live['histories'] && count($errors) >= 3 && count($outage) === count($errors))) {
                    Log::warning('Commission batch blocked by upstream failures', ['failed_count' => count($errors)]);
                    throw new \RuntimeException('Ignite unavailable for entire batch; resume later.');
                }
                foreach ($users as $u) {
                    $id = (int) $u->id;
                    $ba = (string) $u->distributor_id;
                    $record = ['ba_id' => $ba, 'status' => 'ignite_error', 'gross' => null, 'period_gross' => [], 'tx_count' => 0, 'error' => null];
                    if ($retry && ($state['records'][$id]['ba_id'] ?? null) !== $ba) {
                        $record['status'] = 'identity_changed';
                        $record['error'] = 'Local BA changed during scan.';
                    } elseif (array_key_exists($ba, $errors)) {
                        $record['error'] = $errors[$ba];
                        $record['status'] = $errors[$ba] === self::COMMISSION_MISSING ? 'ignite_member_not_found' : 'ignite_error';
                    } elseif (!array_key_exists($ba, $live['histories'])) {
                        $record['error'] = 'Ignite transaction history missing.';
                    } else {
                        try {
                            $calc = $this->earnedCommission($live['histories'][$ba], $ctx['periods'], (float) $state['rate']);
                            $record = array_merge($record, $calc);
                            $record['status'] = $calc['gross'] > 0 ? 'available' : 'no_commission';
                            // Freeze tax calculation inputs for stable pagination; never cache raw PAN/bank data.
                            $hasPan = $this->hasPanForTds($u);
                            $record['tds_rate'] = $hasPan ? 0.02 : 0.20;
                            $record['tds_section'] = $hasPan ? '194-O' : '194J';
                        } catch (\Throwable $e) {
                            $record['error'] = 'Invalid commission transaction data.';
                        }
                    }
                    $state['records'][$id] = $record;
                }
            }
            if ($retry) {
                if ($ids) $state['retry_cursor'] = max($ids);
                if (count($ids) < $batchSize) $state['status'] = 'complete';
            } else {
                if ($users->isNotEmpty()) $state['cursor'] = (int) $users->last()->id;
                if ($users->count() < $batchSize || $state['cursor'] >= $state['max_id']) {
                    $state['phase'] = 'retry';
                    if (!count(array_filter($state['records'], fn($r) => $r['status'] === 'ignite_error'))) $state['status'] = 'complete';
                }
            }
            if ($state['status'] === 'complete') {
                ksort($state['records'], SORT_NUMERIC);
                $state['completed_at'] = now('Asia/Kolkata')->toDateTimeString();
                if (!$store->put($key . ':snapshot:' . $state['snapshot_id'], $state, self::COMMISSION_INDEX_TTL)) throw new \RuntimeException('Cannot persist completed snapshot.');
                if (!$store->put($key . ':published', $state['snapshot_id'], self::COMMISSION_INDEX_TTL)) throw new \RuntimeException('Cannot publish completed snapshot.');
            }
            if (!$store->put($key, $state, self::COMMISSION_INDEX_TTL)) throw new \RuntimeException('Cannot persist commission index.');
            return $state;
        } finally {
            $lock->release();
        }
    }

    /** Gross positive earned cash only. Transaction IDs de-duplicate overlapping periods. */
    private function earnedCommission(array $rows, array $periods, float $rate): array
    {
        $gross = 0.0;
        $per = array_fill(0, count($periods), 0.0);
        $seen = [];
        foreach ($rows as $tx) {
            if (($tx['point_type'] ?? null) !== 'cash_bal' || ($tx['tx_type'] ?? null) !== 'comm') continue;
            if (!is_numeric($tx['amount'] ?? null)) throw new \RuntimeException('Invalid amount.');
            $amount = (float) $tx['amount'];
            if (!is_finite($amount)) throw new \RuntimeException('Invalid amount.');
            if ($amount <= 0 || str_starts_with((string) ($tx['description'] ?? ''), 'wd_')) continue;
            $id = (string) $tx['id'];
            if (isset($seen[$id])) continue;
            $dt = Carbon::parse($tx['created_at'], 'Asia/Hong_Kong')->setTimezone('Asia/Kolkata');
            $inr = round($amount * $rate, 2);
            $matched = false;
            foreach ($periods as $i => $p) {
                if ($dt->gte($p['start']) && $dt->lte($p['end'])) {
                    $per[$i] += $inr;
                    $matched = true;
                }
            }
            if ($matched) { $gross += $inr; $seen[$id] = true; }
        }
        return ['gross' => round($gross, 2), 'period_gross' => array_map(fn($v) => round($v, 2), $per), 'tx_count' => count($seen)];
    }

    private function commissionMeta(array $ctx, ?array $state): array
    {
        return [
            'currency' => ['base' => 'USD', 'display' => 'INR', 'exchange_rate' => $state['rate'] ?? null],
            'period_type' => count($ctx['periods']) > 1 ? 'combined' : $ctx['periods'][0]['type'],
            'filters' => $ctx['filters'], 'periods' => $ctx['publicPeriods'],
            'week_range' => ['start' => $ctx['start']->toDateTimeString(), 'end' => $ctx['end']->toDateTimeString()],
            'snapshot_id' => $state['snapshot_id'] ?? null, 'as_of' => $state['started_at'] ?? null,
            'snapshot_completed_at' => $state['completed_at'] ?? null,
            'refresh_in_progress' => isset($state['refresh_progress']), 'refresh_progress' => $state['refresh_progress'] ?? null,
            'settlement_status' => $ctx['settlement'], 'ignite_calendar_is_settled' => $ctx['calendarSettled'], 'snapshot_settlement_status' => $state['settlement_at_start'] ?? null, 'payout_ready' => false,
            'calculation_basis' => 'gross_positive_cash_commission_by_transaction_date',
        ];
    }

    private function commissionPending(array $ctx, ?array $state, string $status, string $message): array
    {
        $records = $state['records'] ?? [];
        return array_merge($this->commissionMeta($ctx, $state), [
            'success' => true, 'report_complete' => false, 'scan_complete' => ($state['status'] ?? null) === 'complete',
            'report_status' => $status, 'message' => $message,
            'progress' => ['total_distributors' => $state['total'] ?? null, 'scanned' => count($records), 'commission_members_found' => count(array_filter($records, fn($r) => $r['status'] === 'available')), 'phase' => $state['phase'] ?? null],
            'pagination' => null, 'summary' => ['scope' => 'scan', 'total_eligible' => null], 'data' => [], 'purchase_not' => [], 'failed' => [],
        ]);
    }

    private function commissionSlice(array $records, int $page, int $perPage, string $scope): array
    {
        $total = count($records);
        $last = max(1, (int) ceil($total / $perPage));
        return [array_slice($records, ($page - 1) * $perPage, $perPage, true), [
            'current_page' => $page, 'per_page' => $perPage, 'total_distributors' => $total,
            'last_page' => $last, 'has_more' => $page < $last, 'next_page' => $page < $last ? $page + 1 : null,
            'summary_scope' => 'page', 'pagination_scope' => $scope,
        ]];
    }

    // private function commissionIndexResponse(array $ctx, array $state, Request $request)
    // {
    //     $records = $state['records'];
    //     $current = $this->commissionCohort($ctx)->where('id', '<=', $state['max_id'])->pluck('distributor_id', 'id')->all();
    //     $newDistributors = $this->commissionCohort($ctx)->where('id', '>', $state['max_id'])->count();
    //     $snapshotBaIds = array_column($records, 'ba_id');
    //     $cohortMatches = count($records) === $state['total'] && count($current) === $state['total'] && count(array_unique(array_map('strtoupper', $snapshotBaIds))) === count($snapshotBaIds);
    //     if ($cohortMatches) {
    //         foreach ($records as $id => $r) {
    //             if (!isset($current[$id]) || (string) $current[$id] !== $r['ba_id']) { $cohortMatches = false; break; }
    //         }
    //     }
    //     if (!$cohortMatches) {
    //         return response()->json(array_merge($this->commissionMeta($ctx, $state), [
    //             'success' => false, 'report_complete' => false, 'scan_complete' => true, 'report_status' => 'identity_reconciliation_required',
    //             'message' => 'Local distributor cohort changed during/after the scan, or contains duplicate BA IDs. Reconcile identities and refresh the report.',
    //             'data' => [], 'purchase_not' => [], 'failed' => [],
    //         ]), 409);
    //     }
    //     // Recalculate tax from current local PAN data, including existing cached snapshots.
    //     // Use the same rates for page rows and report totals; do not rewrite the cache.
    //     $earnerIds = array_keys(array_filter($records, fn($r) => $r['status'] === 'available'));
    //     foreach (array_chunk($earnerIds, 500) as $ids) {
    //         $taxUsers = $this->commissionCohort($ctx)->with('distributorProfile')
    //             ->whereIn('id', $ids)->get(['id', 'distributor_id', 'complete_pan_card'])->keyBy('id');
    //         foreach ($ids as $id) {
    //             $taxUser = $taxUsers->get($id);
    //             if (!$taxUser || (string) $taxUser->distributor_id !== $records[$id]['ba_id']) {
    //                 throw new \RuntimeException('Local identity changed during tax calculation.');
    //             }
    //             $hasPan = $this->hasPanForTds($taxUser);
    //             $records[$id]['tds_rate'] = $hasPan ? 0.02 : 0.20;
    //             $records[$id]['tds_section'] = $hasPan ? '194-O' : '194J';
    //         }
    //     }
    //     $earners = array_filter($records, fn($r) => $r['status'] === 'available');
    //     $other = array_filter($records, fn($r) => $r['status'] !== 'available');
    //     $failed = array_filter($other, fn($r) => $r['status'] !== 'no_commission');
    //     $pageNo = (int) ($request->input('page') ?? 1);
    //     $size = (int) ($request->input('per_page') ?? 25);
    //     [$page, $pagination] = $this->commissionSlice($earners, $pageNo, $size, 'commission_earners');
    //     $pagination['total_eligible'] = count($earners);
    //     $pagination['total_source_distributors'] = $state['total'];
    //     [$otherPage, $otherPagination] = $this->commissionSlice($other, (int) ($request->input('purchase_not_page') ?? $pageNo), (int) ($request->input('purchase_not_per_page') ?? $size), 'non_earners_and_unresolved');
    //     $users = User::query()->with('distributorProfile')->whereIn('id', array_merge(array_keys($page), array_keys($otherPage)))->get(['id', 'full_name', 'email', 'distributor_id', 'account_type', 'complete_pan_card'])->keyBy('id');
    //     $data = []; $purchaseNot = []; $pageFailed = [];
    //     foreach ([$page, $otherPage] as $group) {
    //         foreach ($group as $id => $r) {
    //             $user = $users->get($id);
    //             if (!$user || $user->account_type !== 'distributor' || (string) $user->distributor_id !== $r['ba_id']) {
    //                 $r['status'] = 'identity_changed'; $r['gross'] = null; $r['error'] = 'Local identity changed; refresh report.'; $user = null;
    //             }
    //             $row = $this->commissionRenderRow($ctx, $r, $user);
    //             if ($r['status'] === 'available') $data[] = $row;
    //             else $purchaseNot[] = $row;
    //             if (!in_array($r['status'], ['available', 'no_commission'], true)) $pageFailed[$id] = ['distributor_id' => $r['ba_id'], 'error' => $r['error']];
    //         }
    //     }
    //     $now = now('Asia/Kolkata');
    //     $asOf = Carbon::parse($state['started_at'], 'Asia/Kolkata');
    //     $periodEnded = $ctx['end']->lt($now);
    //     $snapshotAfterEnd = $ctx['end']->lt($asOf);
    //     $settled = in_array($ctx['settlement'], ['exports_published', 'not_applicable'], true);
    //     $settledAtStart = in_array($state['settlement_at_start'] ?? null, ['exports_published', 'not_applicable'], true);
    //     $identityChanges = count(array_diff_key($pageFailed, $failed));
    //     $coverage = !$failed && !$identityChanges && $cohortMatches;
    //     $complete = $coverage && $periodEnded && $snapshotAfterEnd && $settled && $settledAtStart && $newDistributors === 0 && !isset($state['refresh_progress']);
    //     $status = !$coverage ? 'partial' : (!$periodEnded ? 'period_open' : (!$settled ? 'awaiting_settlement' : ((!$snapshotAfterEnd || !$settledAtStart || $newDistributors > 0) ? 'refresh_required' : 'complete')));
    //     if (isset($state['refresh_progress']) && $status === 'complete') $status = 'refresh_required';
    //     $message = match ($status) {
    //         'partial' => 'Partial commission report. Some members or local identities could not be resolved.',
    //         'period_open' => 'Provisional earned commission. The requested period is still open.',
    //         'refresh_required' => 'Refresh the index: settlement or distributor cohort changed after the snapshot started.',
    //         'awaiting_settlement' => 'The period ended but Ignite has not confirmed settlement.',
    //         default => $earners ? 'Commission data fetched successfully.' : 'No earned commission for this period.',
    //     };
    //     $allGross = 0.0; $allTds = 0.0;
    //     foreach ($earners as $r) { $allGross += $r['gross']; $allTds += round($r['gross'] * $r['tds_rate'], 2); }
    //     $response = array_merge($this->commissionMeta($ctx, $state), [
    //         'success' => !$request->boolean('require_complete') || $complete,
    //         'report_complete' => $complete, 'scan_complete' => true, 'coverage_complete' => $coverage,
    //         'report_status' => $status, 'message' => $message, 'snapshot_stale' => isset($state['refresh_progress']) || ($periodEnded && (!$snapshotAfterEnd || ($settled && !$settledAtStart) || $newDistributors > 0)) || (!$periodEnded && $asOf->lt($now->copy()->subMinutes(15))),
    //         'pagination' => $pagination, 'purchase_not_pagination' => $otherPagination,
    //         'summary' => [
    //             'scope' => 'page', 'total_distributors' => count($page), 'total_eligible' => count($data),
    //             'processed_distributors' => count($data), 'skipped_count' => count($pageFailed), 'failed_count' => count($pageFailed),
    //             'total_gross' => round(array_sum(array_column($data, 'gross_commission')), 2),
    //             'total_tds' => round(array_sum(array_column($data, 'tds_amount')), 2), 'total_net' => round(array_sum(array_column($data, 'net_commission')), 2),
    //         ],
    //         'report_summary' => [
    //             'scope' => 'snapshot', 'total_distributors' => $state['total'], 'scanned_distributors' => count($records), 'new_distributors_since_snapshot' => $newDistributors,
    //             'total_eligible' => count($earners), 'no_commission_count' => count($other) - count($failed),
    //             'failed_count' => count($failed) + $identityChanges, 'total_gross' => round($allGross, 2), 'total_tds' => round($allTds, 2), 'total_net' => round($allGross - $allTds, 2),
    //         ],
    //         'data' => $data, 'purchase_not' => $purchaseNot, 'failed' => array_values($pageFailed),
    //     ]);
    //     return response()->json($response, $request->boolean('require_complete') && !$complete ? ($coverage ? 409 : 503) : 200);
    // }
    
    private function commissionIndexResponse(
    array $ctx,
    array $state,
    Request $request
) {
    $records = $state['records'];
    $scanComplete = ($state['status'] ?? null) === 'complete';

    /*
    |--------------------------------------------------------------------------
    | Current Distributor Cohort
    |--------------------------------------------------------------------------
    */

    $current = $this->commissionCohort($ctx)
        ->useWritePdo()
        ->where('id', '<=', $state['max_id'])
        ->pluck('distributor_id', 'id')
        ->all();

    $newDistributors = $this->commissionCohort($ctx)
        ->useWritePdo()
        ->where('id', '>', $state['max_id'])
        ->count();

    /*
    |--------------------------------------------------------------------------
    | Normalize BA IDs
    |--------------------------------------------------------------------------
    */

    $normalizeBa = static function ($ba) {
        return preg_replace(
            '/-001$/',
            '',
            strtoupper(trim((string) $ba))
        );
    };

    /*
    |--------------------------------------------------------------------------
    | Check Duplicate BA IDs
    |--------------------------------------------------------------------------
    */

    $snapshotBaIds = array_column($records, 'ba_id');

    $snapshotDuplicates = collect($snapshotBaIds)
        ->map($normalizeBa)
        ->filter(fn ($ba) => $ba !== '')
        ->countBy()
        ->filter(fn ($count) => $count > 1)
        ->keys()
        ->all();

    $databaseDuplicates = User::query()
        ->useWritePdo()
        ->whereNotNull('distributor_id')
        ->where('distributor_id', '!=', '')
        ->pluck('distributor_id')
        ->map($normalizeBa)
        ->filter(fn ($ba) => $ba !== '')
        ->countBy()
        ->filter(fn ($count) => $count > 1)
        ->keys()
        ->all();

    $duplicateBaIds = array_unique(array_merge(
        $snapshotDuplicates,
        $databaseDuplicates
    ));

    $duplicateLookup = array_fill_keys(
        $duplicateBaIds,
        true
    );

    /*
    |--------------------------------------------------------------------------
    | Identify Conflicting Distributors
    |--------------------------------------------------------------------------
    */

    $identityConflicts = [];

    foreach ($records as $id => &$record) {

        $baId = $normalizeBa($record['ba_id'] ?? '');

        $reason = null;

        if ($baId === '') {

            $reason = 'Invalid or missing BA ID.';

        } elseif (isset($duplicateLookup[$baId])) {

            $reason = 'Duplicate BA ID detected.';

        } elseif (!isset($current[$id])) {

            $reason = 'Distributor no longer exists in report cohort.';

        } elseif (
            (string) $current[$id] !==
            (string) $record['ba_id']
        ) {

            $reason = 'Distributor BA ID changed after snapshot.';

        } elseif (
            ($record['status'] ?? null) === 'identity_changed'
        ) {

            $reason = $record['error']
                ?? 'Distributor identity requires reconciliation.';
        }

        if ($reason !== null) {

            $identityConflicts[$id] = [
                'user_id' => $id,
                'snapshot_ba_id' => $record['ba_id'],
                'current_ba_id' => $current[$id] ?? null,
                'reason' => $reason,
            ];

            // Exclude only the conflicting distributor.
            $record['status'] = 'identity_changed';
            $record['gross'] = null;
            $record['period_gross'] = [];
            $record['tds_rate'] = null;
            $record['tds_section'] = null;
            $record['error'] = $reason;
        }
    }

    unset($record);

    /*
    |--------------------------------------------------------------------------
    | Recalculate Existing TDS
    |--------------------------------------------------------------------------
    */

    $earnerIds = array_keys(array_filter(
        $records,
        fn ($r) => $r['status'] === 'available'
    ));

    foreach (array_chunk($earnerIds, 500) as $ids) {

        $taxUsers = $this->commissionCohort($ctx)
            ->useWritePdo()
            ->with('distributorProfile')
            ->whereIn('id', $ids)
            ->get([
                'id',
                'distributor_id',
                'complete_pan_card',
            ])
            ->keyBy('id');

        foreach ($ids as $id) {

            $taxUser = $taxUsers->get($id);

            if (
                !$taxUser ||
                (string) $taxUser->distributor_id !==
                (string) $records[$id]['ba_id']
            ) {

                // Do not block the complete report.
                $records[$id]['status'] = 'identity_changed';
                $records[$id]['gross'] = null;
                $records[$id]['period_gross'] = [];
                $records[$id]['tds_rate'] = null;
                $records[$id]['tds_section'] = null;

                $records[$id]['error'] =
                    'Local identity changed during tax calculation.';

                $identityConflicts[$id] = [
                    'user_id' => $id,
                    'snapshot_ba_id' => $records[$id]['ba_id'],
                    'current_ba_id' => $taxUser?->distributor_id,
                    'reason' => $records[$id]['error'],
                ];

                continue;
            }

            // Preserve existing TDS calculation
            $hasPan = $this->hasPanForTds($taxUser);

            $records[$id]['tds_rate'] = $hasPan
                ? 0.02
                : 0.20;

            $records[$id]['tds_section'] = $hasPan
                ? '194-O'
                : '194J';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Report Cohort Validation
    |--------------------------------------------------------------------------
    */

    $cohortMatches =
        count($records) === (int) $state['total']
        && count($current) === (int) $state['total']
        && empty($identityConflicts)
        && empty(array_diff_key($current, $records));

    if (($scanComplete && !$cohortMatches) || !empty($identityConflicts)) {

        Log::warning(
            '[COMMISSION][IDENTITY_RECONCILIATION]',
            [
                'week' => $ctx['filters']['week'] ?? null,
                'year' => $ctx['filters']['year'] ?? null,

                'snapshot_total' => $state['total'],
                'snapshot_records' => count($records),
                'current_total' => count($current),
                'new_distributors' => $newDistributors,

                'conflict_count' => count($identityConflicts),

                'conflicts' => array_slice(
                    array_values($identityConflicts),
                    0,
                    100
                ),
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Separate Commission Earners
    |--------------------------------------------------------------------------
    */

    $earners = array_filter(
        $records,
        fn ($r) => $r['status'] === 'available'
    );

    $other = array_filter(
        $records,
        fn ($r) => $r['status'] !== 'available'
    );

    $failed = array_filter(
        $other,
        fn ($r) => $r['status'] !== 'no_commission'
    );

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */

    $pageNo = (int) ($request->input('page') ?? 1);

    $size = (int) ($request->input('per_page') ?? 25);

    [$page, $pagination] = $this->commissionSlice(
        $earners,
        $pageNo,
        $size,
        'commission_earners'
    );

    $pagination['total_eligible'] = count($earners);

    $pagination['total_source_distributors'] =
        $state['total'];

    [$otherPage, $otherPagination] =
        $this->commissionSlice(
            $other,
            (int) (
                $request->input('purchase_not_page')
                ?? $pageNo
            ),
            (int) (
                $request->input('purchase_not_per_page')
                ?? $size
            ),
            'non_earners_and_unresolved'
        );

    /*
    |--------------------------------------------------------------------------
    | Fetch Distributor Details
    |--------------------------------------------------------------------------
    */

    $users = User::query()
        ->useWritePdo()
        ->with('distributorProfile')
        ->whereIn(
            'id',
            array_merge(
                array_keys($page),
                array_keys($otherPage)
            )
        )
        ->get([
            'id',
            'full_name',
            'email',
            'distributor_id',
            'account_type',
            'complete_pan_card',
        ])
        ->keyBy('id');

    $data = [];
    $purchaseNot = [];
    $pageFailed = [];

    /*
    |--------------------------------------------------------------------------
    | Prepare Response Rows
    |--------------------------------------------------------------------------
    */

    foreach ([$page, $otherPage] as $group) {

        foreach ($group as $id => $r) {

            $user = $users->get($id);

            if (
                !$user ||
                $user->account_type !== 'distributor' ||
                (string) $user->distributor_id !==
                (string) $r['ba_id']
            ) {

                $r['status'] = 'identity_changed';
                $r['gross'] = null;
                $r['period_gross'] = [];
                $r['tds_rate'] = null;
                $r['tds_section'] = null;
                $r['error'] =
                    'Local identity changed; refresh report.';

                $user = null;
            }

            // Never attach personal or bank details
            // to an unresolved BA identity.
            if ($r['status'] === 'identity_changed') {

                $user = null;
            }

            $row = $this->commissionRenderRow(
                $ctx,
                $r,
                $user
            );

            if ($r['status'] === 'available') {

                $data[] = $row;

            } else {

                $purchaseNot[] = $row;
            }

            if (!in_array(
                $r['status'],
                ['available', 'no_commission'],
                true
            )) {

                $pageFailed[$id] = [
                    'distributor_id' => $r['ba_id'],
                    'error' => $r['error'],
                ];

                // Keep overall commission totals consistent
                // if identity changed during response rendering.
                if (isset($earners[$id])) {

                    unset($earners[$id]);

                    $other[$id] = $r;
                    $failed[$id] = $r;

                    $cohortMatches = false;

                } elseif (!isset($failed[$id])) {

                    $other[$id] = $r;
                    $failed[$id] = $r;

                    $cohortMatches = false;
                }
            }
        }
    }

    $pagination['total_eligible'] = count($earners);

    /*
    |--------------------------------------------------------------------------
    | Report Completion Status
    |--------------------------------------------------------------------------
    */

    $now = now('Asia/Kolkata');

    $asOf = Carbon::parse(
        $state['started_at'],
        'Asia/Kolkata'
    );

    $periodEnded = $ctx['end']->lt($now);

    $snapshotAfterEnd = $ctx['end']->lt($asOf);

    $settled = in_array(
        $ctx['settlement'],
        ['exports_published', 'not_applicable'],
        true
    );

    $settledAtStart = in_array(
        $state['settlement_at_start'] ?? null,
        ['exports_published', 'not_applicable'],
        true
    );

    $identityChanges = count(
        array_diff_key($pageFailed, $failed)
    );

    $coverage =
        $scanComplete
        && !$failed
        && !$identityChanges
        && $cohortMatches;

    $complete =
        $coverage
        && $periodEnded
        && $snapshotAfterEnd
        && $settled
        && $settledAtStart
        && $newDistributors === 0
        && !isset($state['refresh_progress']);

    /*
    |--------------------------------------------------------------------------
    | Report Status
    |--------------------------------------------------------------------------
    */

    $status = !$coverage
        ? 'partial'
        : (
            !$periodEnded
                ? 'period_open'
                : (
                    !$settled
                        ? 'awaiting_settlement'
                        : (
                            !$snapshotAfterEnd ||
                            !$settledAtStart ||
                            $newDistributors > 0
                                ? 'refresh_required'
                                : 'complete'
                        )
                )
        );

    if (
        isset($state['refresh_progress']) &&
        $status === 'complete'
    ) {
        $status = 'refresh_required';
    }

    $message = !$scanComplete
        ? 'Provisional commission data from scanned distributors. Synchronization is in progress; totals are incomplete.'
        : match ($status) {

        'partial' =>
            'Commission data fetched. Some distributor identities could not be resolved and have been excluded from commission totals.',

        'period_open' =>
            'Provisional earned commission. The requested period is still open.',

        'refresh_required' =>
            'Refresh the index: settlement or distributor cohort changed after the snapshot started.',

        'awaiting_settlement' =>
            'The period ended but Ignite has not confirmed settlement.',

        default => $earners
            ? 'Commission data fetched successfully.'
            : 'No earned commission for this period.',
    };

    /*
    |--------------------------------------------------------------------------
    | Calculate Overall Commission Summary
    |--------------------------------------------------------------------------
    */

    $allGross = 0.0;
    $allTds = 0.0;

    foreach ($earners as $r) {

        $allGross += (float) $r['gross'];

        $allTds += round(
            (float) $r['gross'] *
            (float) $r['tds_rate'],
            2
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Final Response
    |--------------------------------------------------------------------------
    */

    $response = array_merge(
        $this->commissionMeta($ctx, $state),
        [
            'success' =>
                !$request->boolean('require_complete')
                || $complete,

            'report_complete' => $complete,

            'scan_complete' => $scanComplete,

            'progress' => [
                'total_distributors' => $state['total'],
                'scanned' => count($records),
                'commission_members_found' => count($earners),
                'phase' => $state['phase'] ?? null,
            ],

            'building_snapshot_id' => $state['building_snapshot_id'] ?? null,
            'provisional' => !$scanComplete,

            'coverage_complete' => $coverage,

            'report_status' => $status,

            'message' => $message,

            'snapshot_stale' =>
                !$cohortMatches
                || isset($state['refresh_progress'])
                || (
                    $periodEnded &&
                    (
                        !$snapshotAfterEnd
                        || ($settled && !$settledAtStart)
                        || $newDistributors > 0
                    )
                )
                || (
                    !$periodEnded &&
                    $asOf->lt(
                        $now->copy()->subMinutes(15)
                    )
                ),

            'pagination' => $pagination,

            'purchase_not_pagination' => $otherPagination,

            'summary' => [

                'scope' => 'page',

                'total_distributors' => count($page),

                'total_eligible' => count($data),

                'processed_distributors' => count($data),

                'skipped_count' => count($pageFailed),

                'failed_count' => count($pageFailed),

                'total_gross' => round(
                    array_sum(
                        array_column(
                            $data,
                            'gross_commission'
                        )
                    ),
                    2
                ),

                'total_tds' => round(
                    array_sum(
                        array_column(
                            $data,
                            'tds_amount'
                        )
                    ),
                    2
                ),

                'total_net' => round(
                    array_sum(
                        array_column(
                            $data,
                            'net_commission'
                        )
                    ),
                    2
                ),
            ],

            'report_summary' => [

                'scope' => $scanComplete ? 'snapshot' : 'partial_snapshot',

                'total_distributors' => $state['total'],

                'scanned_distributors' => count($records),

                'new_distributors_since_snapshot' =>
                    $newDistributors,

                'total_eligible' => count($earners),

                'no_commission_count' =>
                    count($other) - count($failed),

                'failed_count' =>
                    count($failed) + $identityChanges,

                'total_gross' => round($allGross, 2),

                'total_tds' => round($allTds, 2),

                'total_net' => round(
                    $allGross - $allTds,
                    2
                ),
            ],

            'data' => $data,

            'purchase_not' => $purchaseNot,

            'failed' => array_values($pageFailed),
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | Return Response
    |--------------------------------------------------------------------------
    */

    return response()->json(
        $response,
        $request->boolean('require_complete') && !$complete
            ? ($coverage ? 409 : 503)
            : 200
    );
}

    // private function commissionRenderRow(array $ctx, array $r, $user): array
    // {
    //     $profile = $user?->distributorProfile;
    //     $known = in_array($r['status'], ['available', 'no_commission'], true);
    //     $gross = $known ? (float) $r['gross'] : null;
    //     $rate = $r['status'] === 'available' ? (float) $r['tds_rate'] : null;
    //     $tds = $known ? round($gross * ($rate ?? 0), 2) : null;
    //     $breakdown = [];
    //     foreach ($ctx['publicPeriods'] as $i => $p) {
    //         $g = $known ? (float) ($r['period_gross'][$i] ?? 0) : null;
    //         $t = $known ? round($g * ($rate ?? 0), 2) : null;
    //         $breakdown[] = array_merge($p, ['gross_commission' => $g, 'tds_amount' => $t, 'net_commission' => $known ? round($g - $t, 2) : null]);
    //     }
    //     return [
    //         'ba_id' => $this->stripBaIdSuffix($r['ba_id']), 'distributor_name' => $user?->full_name, 'email' => $user?->email,
    //         'week' => $ctx['filters']['week'], 'year' => $ctx['filters']['year'], 'commission_status' => $r['status'],
    //         'period_type' => count($ctx['periods']) > 1 ? 'combined' : $ctx['periods'][0]['type'], 'breakdown' => $breakdown,
    //         'gross_commission' => $gross, 'tds_section' => $rate !== null ? $r['tds_section'] : null,
    //         'tds_rate_percent' => $rate !== null ? round($rate * 100, 2) : null, 'tds_amount' => $tds, 'net_commission' => $known ? round($gross - $tds, 2) : null,
    //         'gst_in' => $profile?->gst_in ?: '-', 'pan_verified' => (bool) ($profile?->pan_verified ?? false),
    //         'bank_holder_name' => $profile?->bank_holder_name ?? '-', 'bank_ifsc' => $profile?->bank_ifsc ?? '-',
    //         'pan_number' => $user?->complete_pan_card ?? '-', 'bank_account_number' => $profile?->complete_bank_account ?? '-',
    //         'transaction_count' => $known ? $r['tx_count'] : null,
    //     ];
    // }
    
    private function commissionRenderRow(
        array $ctx,
        array $r,
        $user
    ): array {
        $profile = $user?->distributorProfile;
    
        // ==================================================
        // BANK ACCOUNT: PRIMARY + LEGACY FALLBACK
        // ==================================================
    
        $bankAccount = trim(
            (string) ($profile?->complete_bank_account ?? '')
        );
    
        // If bank account is missing in distributor_profiles
        if (
            $user &&
            !empty($user->distributor_id) &&
            in_array(
                strtoupper($bankAccount),
                ['', '-', 'NULL', 'NA', 'N/A'],
                true
            )
        ) {
            $legacyAccounts = \Illuminate\Support\Facades\DB::table(
                'legacy_import_customers_bas'
            )
                ->where('user_id', $user->id)
                ->whereRaw(
                    "JSON_UNQUOTE(
                        JSON_EXTRACT(source_data, '$.ba_id')
                    ) = ?",
                    [trim($user->distributor_id)]
                )
                ->selectRaw("
                    JSON_UNQUOTE(
                        JSON_EXTRACT(
                            source_data,
                            '$.bank_account_number_decrypted'
                        )
                    ) AS bank_account
                ")
                ->pluck('bank_account')
                ->map(fn ($value) => trim((string) $value))
                ->filter(fn ($value) => preg_match('/^[0-9]+$/D', $value))
                ->uniqueStrict()
                ->values();
    
            $bankAccount = $legacyAccounts->count() === 1
                ? $legacyAccounts->first()
                : '-';
        }
    
        // Default value if bank account is unavailable
        if (
            in_array(
                strtoupper($bankAccount),
                ['', '-', 'NULL', 'NA', 'N/A'],
                true
            )
        ) {
            $bankAccount = '-';
        }
    
        // ==================================================
        // EXISTING COMMISSION CALCULATION
        // ==================================================
    
        $known = in_array(
            $r['status'],
            ['available', 'no_commission'],
            true
        );
    
        $gross = $known
            ? (float) $r['gross']
            : null;
    
        $rate = $r['status'] === 'available'
            ? (float) $r['tds_rate']
            : null;
    
        $tds = $known
            ? round($gross * ($rate ?? 0), 2)
            : null;
    
        $breakdown = [];
    
        foreach ($ctx['publicPeriods'] as $i => $p) {
    
            $g = $known
                ? (float) ($r['period_gross'][$i] ?? 0)
                : null;
    
            $t = $known
                ? round($g * ($rate ?? 0), 2)
                : null;
    
            $breakdown[] = array_merge($p, [
                'gross_commission' => $g,
    
                'tds_amount' => $t,
    
                'net_commission' => $known
                    ? round($g - $t, 2)
                    : null,
            ]);
        }
    
        // ==================================================
        // RESPONSE - EXISTING KEYS UNCHANGED
        // ==================================================
    
        return [
            'ba_id' => $this->stripBaIdSuffix($r['ba_id']),
    
            'distributor_name' => $user?->full_name,
    
            'email' => $user?->email,
    
            'week' => $ctx['filters']['week'],
    
            'year' => $ctx['filters']['year'],
    
            'commission_status' => $r['status'],
    
            'period_type' => count($ctx['periods']) > 1
                ? 'combined'
                : $ctx['periods'][0]['type'],
    
            'breakdown' => $breakdown,
    
            'gross_commission' => $gross,
    
            'tds_section' => $rate !== null
                ? $r['tds_section']
                : null,
    
            'tds_rate_percent' => $rate !== null
                ? round($rate * 100, 2)
                : null,
    
            'tds_amount' => $tds,
    
            'net_commission' => $known
                ? round($gross - $tds, 2)
                : null,
    
            'gst_in' => $profile?->gst_in ?: '-',
    
            'pan_verified' => (bool) (
                $profile?->pan_verified ?? false
            ),
    
            'bank_holder_name' => 
                $profile?->bank_holder_name ?? '-',
    
            'bank_ifsc' => 
                $profile?->bank_ifsc ?? '-',
    
            'pan_number' => 
                $user?->complete_pan_card ?? '-',
    
            // UPDATED: Bank account with legacy fallback
            'bank_account_number' => $bankAccount,
    
            'transaction_count' => $known
                ? $r['tx_count']
                : null,
        ];
    }

    // ============================================================
    // REPORT #2: Weekly Commission Report (with per-distributor TDS)
    // ============================================================
    /**
     * GET /api/finance/weekly-commission-report?year=2026&weeks=12&ba_id=optional
     */
    public function weeklyCommissionReport(Request $request)
    {
        $request->validate([
            'year'      => 'nullable|integer|min:2020|max:2100',
            'weeks'     => 'nullable|integer|min:1|max:53',
            'ba_id'     => 'nullable|string|max:100',
            'week'      => 'nullable|integer|min:1|max:53',
            'from_date' => 'nullable|date_format:Y-m-d|required_with:to_date',
            'to_date'   => 'nullable|date_format:Y-m-d|required_with:from_date|after_or_equal:from_date',
            'page' => 'nullable|integer|min:1|max:1000000',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $hasWeek  = $request->filled('week') && $request->filled('year');
        $hasRange = $request->filled('from_date') && $request->filled('to_date');
        $hasYear  = $request->filled('year');

        if (!$hasWeek && !$hasRange && !$hasYear) {
            return response()->json([
                'success' => false,
                'message' => 'Provide year (last N weeks), or week+year, or from_date+to_date.',
            ], 422);
        }

        $baId = $request->input('ba_id');
        $weeks = null;

        // ---------- Build week windows ----------
        $weekWindows = [];

        if ($hasYear) {
            $year = (int) $request->year;
            $calendar = $this->getRawCalendar($year);
            if (!$calendar) {
                return response()->json([
                    'success' => false,
                    'message' => "Sales calendar for {$year} not available",
                ], 422);
            }

            $allWindows = $this->buildWeekWindows($calendar);

            if ($hasWeek) {
                $one = null;
                foreach ($allWindows as $w) {
                    if ($w['week_no'] === (int) $request->week) {
                        $one = $w;
                        break;
                    }
                }
                if (!$one) {
                    return response()->json([
                        'success' => false,
                        'message' => "Week {$request->week} not in calendar {$year}",
                    ], 422);
                }
                $weekWindows[] = $one;
            } else {
                // last N weeks
                $weeks = min(max((int) $request->input('weeks', 12), 1), 53);
                $weekWindows = array_slice($allWindows, -$weeks);
            }
        }

        if ($hasRange) {
            $rStart = Carbon::parse($request->from_date, 'Asia/Kolkata')->startOfDay();
            $rEnd   = Carbon::parse($request->to_date,   'Asia/Kolkata')->endOfDay();

            if ($rStart->diffInDays($rEnd) > 366) {
                return response()->json([
                    'success' => false,
                    'message' => 'Date range cannot exceed 366 days.',
                ], 422);
            }

            // Multi-year: fetch calendar for both years
            $years = array_unique([$rStart->year, $rEnd->year]);
            $rangeWindows = [];
            foreach ($years as $y) {
                $cal = $this->getRawCalendar((int) $y);
                if (!$cal) continue;
                foreach ($this->buildWeekWindows($cal) as $w) {
                    if ($w['end']->gte($rStart) && $w['start']->lte($rEnd)) {
                        // clamp
                        if ($w['start']->lt($rStart)) $w['start'] = $rStart->copy();
                        if ($w['end']->gt($rEnd))     $w['end']   = $rEnd->copy();
                        $w['_year'] = (int) $y;
                        $w['is_current'] = false;
                        $w['is_settled'] = $w['end']->lt(now('Asia/Kolkata'));
                        $rangeWindows[] = $w;
                    }
                }
            }

            // Merge with week windows (dedup by year+week_no)
            $existing = [];
            foreach ($weekWindows as $w) {
                $existing[($w['_year'] ?? ($hasYear ? $year : 0)) . ':' . $w['week_no']] = true;
            }
            foreach ($rangeWindows as $w) {
                $key = $w['_year'] . ':' . $w['week_no'];
                if (isset($existing[$key])) continue;
                $existing[$key] = true;
                $weekWindows[] = $w;
            }

            // sort by start
            usort($weekWindows, fn($a, $b) => $a['start'] <=> $b['start']);
        }

        if (empty($weekWindows)) {
            return response()->json([
                'success' => false,
                'message' => 'No weeks/range resolved.',
            ], 422);
        }

        $usdRate = (float) Cache::remember('usd_to_inr_rate', 3600, function () {
            return \App\Models\Setting::where('group', 'exchange_rate')
                ->where('key', 'usd_to_inr')->value('value') ?: 0;
        });

        if ($usdRate <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Exchange rate not configured. Contact admin.',
            ], 500);
        }

        $query = User::query()
            ->with(['distributorProfile'])
            ->where('account_type', 'distributor')
            ->whereNotNull('distributor_id')
            ->where('distributor_id', '!=', '')
            ->select('id', 'full_name', 'email', 'distributor_id', 'complete_pan_card')
            ->orderBy('id');

        if ($baId) $query->where('distributor_id', $baId);

        $page = $query->paginate((int) ($request->input('per_page') ?? 25), ['*'], 'page', (int) ($request->input('page') ?? 1));
        $distributors = $page->getCollection();
        if ($page->total() === 0) {
            return response()->json(['success' => false, 'message' => 'No distributors found'], 404);
        }

        $cutoff = $weekWindows[0]['start'];

        // TDS info map
        $tdsInfoMap = [];
        foreach ($distributors as $dist) {
            $hasPanCard = $this->hasPanForTds($dist);
            $tdsInfoMap[$dist->distributor_id] = [
                'tds_rate'    => $hasPanCard ? 0.02 : 0.20,
                'tds_section' => $hasPanCard ? '194-O' : '194J',
            ];
        }

        $lastEnd = collect($weekWindows)->max(fn($w) => $w['end']);
        $live = $this->fetchLivePointTxs($distributors->pluck('distributor_id')->all(), $cutoff, $lastEnd);
        if ($live['failed']) {
            return $this->incompleteLiveReport($live['failed']);
        }

        $perDistributor = [];
        $failed = [];

        foreach ($distributors as $dist) {
            try {
                $transactions = array_map(function (array $row) use ($usdRate) {
                    $row['_usd_rate'] = $usdRate;
                    return $row;
                }, $live['histories'][$dist->distributor_id] ?? []);
                $buckets = $this->bucketByWeek($transactions, $weekWindows);

                $perDistributor[$dist->distributor_id] = [
                    'distributor' => $dist,
                    'buckets'     => $buckets,
                ];
            } catch (\Throwable $e) {
                $failed[] = [
                    'distributor_id' => $dist->distributor_id,
                    'error'          => $e->getMessage(),
                ];
                Log::warning('Weekly report failed for distributor', [
                    'ba_id' => $dist->distributor_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($failed) {
            return $this->incompleteLiveReport(array_map(fn($row) => [
                'distributor_id' => $row['distributor_id'],
                'error' => 'Commission calculation failed.',
            ], $failed));
        }

        $weekRows = [];

        // Latest first
        foreach (array_reverse($weekWindows) as $win) {
            $weekNo = $win['week_no'];

            $aggCashUsd = 0;
            $aggGreen = 0;
            $aggYellow = 0;
            $aggBlue = 0;
            $aggCvLeft = 0;
            $aggCvRight = 0;
            $aggTdsInr = 0;
            $aggNetInr = 0;
            $txCount = 0;
            $distributorsInWeek = [];

            foreach ($perDistributor as $distBaId => $entry) {
                $b = $entry['buckets'][$this->windowKey($win)] ?? null;
                if (!$b) continue;

                $cash   = (float) ($b['cash_bal']   ?? 0);
                $green  = (float) ($b['green_bal']  ?? 0);
                $yellow = (float) ($b['yellow_bal'] ?? 0);
                $blue   = (float) ($b['blue_bal']   ?? 0);
                $cvL    = (float) ($b['pv1_bal']    ?? 0);
                $cvR    = (float) ($b['pv2_bal']    ?? 0);
                $tc     = (int)   ($b['tx_count']   ?? 0);

                if ($tc === 0) continue;

                $tdsInfo            = $tdsInfoMap[$distBaId] ?? ['tds_rate' => 0.20, 'tds_section' => '194J'];
                $grossCommissionInr = (float) ($b['gross_commission_inr'] ?? 0);
                $tdsAmountInr       = round($grossCommissionInr * $tdsInfo['tds_rate'], 2);
                $netCommissionInr   = round($grossCommissionInr - $tdsAmountInr, 2);

                $aggCashUsd += $cash;
                $aggGreen   += $green;
                $aggYellow  += $yellow;
                $aggBlue    += $blue;
                $aggCvLeft  += $cvL;
                $aggCvRight += $cvR;
                $aggTdsInr  += $tdsAmountInr;
                $aggNetInr  += $netCommissionInr;
                $txCount    += $tc;

                $distributorsInWeek[] = [
                    'ba_id'       => $distBaId,
                    'name'        => $entry['distributor']->full_name,
                    'cash_usd'    => round($cash, 4),
                    'cash_inr'    => round($cash * $usdRate, 2),
                    'green_coin'  => round($green, 4),
                    'yellow_coin' => round($yellow, 4),
                    'blue_coin'   => round($blue, 4),
                    'cv_left'     => round($cvL, 4),
                    'cv_right'    => round($cvR, 4),
                    'tx_count'    => $tc,
                    'tds_section'      => $tdsInfo['tds_section'],
                    'tds_rate_percent' => round($tdsInfo['tds_rate'] * 100, 2),
                    'gross_commission_inr' => $grossCommissionInr,
                    'tds_amount_inr'   => $tdsAmountInr,
                    'net_commission_inr' => $netCommissionInr,
                ];
            }

            // Keep zero-transaction weeks so the frontend can merge every page consistently.

            $weekRows[] = [
                'week_no'    => $weekNo,
                'year'       => $win['_year'] ?? $year ?? null,
                'start'      => $win['start']->format('Y-m-d H:i:s'),
                'end'        => $win['end']->format('Y-m-d H:i:s'),
                'is_current' => $win['is_current'],
                'is_settled' => $win['is_settled'],
                'total_cash_usd'     => round($aggCashUsd, 4),
                'total_cash_inr'     => round($aggCashUsd * $usdRate, 2),
                'total_green_coin'   => round($aggGreen, 4),
                'total_yellow_coin'  => round($aggYellow, 4),
                'total_blue_coin'    => round($aggBlue, 4),
                'total_cv_left'      => round($aggCvLeft, 4),
                'total_cv_right'     => round($aggCvRight, 4),
                'total_tx_count'     => $txCount,
                'distributor_count'  => count($distributorsInWeek),
                'total_tds_inr'      => round($aggTdsInr, 2),
                'total_net_commission_inr' => round($aggNetInr, 2),
                'distributors'       => $distributorsInWeek,
            ];

            if ($weeks !== null && count($weekRows) >= $weeks) break;
        }

        return response()->json([
            'success'  => true,
            'message'  => empty($weekRows)
                ? 'No commission data found for the given filters.'
                : 'Weekly commission report fetched successfully.',
            'currency' => [
                'base'          => 'USD',
                'display'       => 'INR',
                'exchange_rate' => $usdRate,
            ],
            'filters' => [
                'year'      => $year ?? null,
                'weeks'     => $weeks,
                'week'      => $hasWeek ? (int) $request->week : null,
                'from_date' => $hasRange ? $request->from_date : null,
                'to_date'   => $hasRange ? $request->to_date   : null,
                'ba_id'     => $baId,
            ],
            'pagination' => $this->reportPagination($page),
            'summary' => [
                'scope' => 'page',
                'total_distributors' => $distributors->count(),
                'weeks_returned'     => count($weekRows),
                'failed_count'       => count($failed),
            ],
            'weeks'  => $weekRows,
            'failed' => $failed,
        ]);
    }

    // ============================================================
    // DECRYPT HELPER (masking removed)
    // ============================================================

    private function decryptField(?string $encrypted): ?string
    {
        if (empty($encrypted)) {
            return null;
        }

        // Layer 1: Serialized string (s:N:"value";) — most likely case
        if (preg_match('/^s:\d+:"(.*)";$/s', $encrypted, $m)) {
            return $m[1];
        }

        // Layer 2: Try Crypt::decryptString (properly encrypted)
        try {
            $decrypted = \Crypt::decryptString($encrypted);

            // Decrypted value might itself be serialized
            if (preg_match('/^s:\d+:"(.*)";$/s', $decrypted, $m)) {
                return $m[1];
            }

            return $decrypted;
        } catch (\Throwable $e) {
            // Layer 3: Plain value (already decrypted / not encrypted)
            return $encrypted;
        }
    }

    // ============================================================
    // CALENDAR HELPERS (use start_at / end_at — exact boundaries)
    // ============================================================

    /**
     * Exact week boundaries from Ignite Sales Calendar (IST).
     * Uses start_at / end_at (UTC+8) → IST.
     */
    private function getWeekRange(int $week, int $year): array
    {
        $calendar = Cache::remember("ignite_calendar_{$year}", 86400, function () use ($year) {
            $resp = $this->ignite->salesCalendar($year);
            return ($resp['code'] ?? null) === ResultCode::OK->value ? $resp['data'] : null;
        });

        if (!$calendar) {
            throw new \Exception("Could not fetch Ignite Sales Calendar for year {$year}");
        }

        foreach (($calendar['months'] ?? []) as $month) {
            foreach (($month['weeks'] ?? []) as $w) {
                if ((int) ($w['week_no'] ?? 0) === $week) {
                    // Prefer start_at / end_at (exact boundaries); fallback to start_date/end_date
                    $startRaw = $w['start_at'] ?? ($w['start_date'] ?? '') . ' 00:00:00';
                    $endRaw   = $w['end_at']   ?? null;

                    $startIst = Carbon::parse($startRaw, 'Asia/Hong_Kong')
                        ->setTimezone('Asia/Kolkata');

                    if ($endRaw) {
                        $endIst = Carbon::parse($endRaw, 'Asia/Hong_Kong')
                            ->setTimezone('Asia/Kolkata')
                            ->subMicrosecond();
                    } else {
                        $endIst = Carbon::parse(($w['end_date'] ?? '') . ' 00:00:00', 'Asia/Hong_Kong')
                            ->addDay()
                            ->setTimezone('Asia/Kolkata')
                            ->subMicrosecond();
                    }

                    return [$startIst, $endIst];
                }
            }
        }

        throw new \Exception("Week {$week} not found in Ignite Calendar for year {$year}");
    }

    private function getRawCalendar(int $year): ?array
    {
        return Cache::remember("ignite_calendar_raw_{$year}", 21600, function () use ($year) {
            try {
                $resp = $this->ignite->salesCalendar($year);
                return ($resp['code'] ?? null) === ResultCode::OK->value
                    ? ($resp['data'] ?? null)
                    : null;
            } catch (\Throwable $e) {
                Log::warning('Ignite salesCalendar failed', ['year' => $year, 'error' => $e->getMessage()]);
                return null;
            }
        });
    }

    private function buildWeekWindows(array $calendar): array
    {
        $windows = [];

        foreach (($calendar['months'] ?? []) as $month) {
            foreach (($month['weeks'] ?? []) as $w) {
                if (empty($w['start_date']) && empty($w['start_at'])) {
                    continue;
                }

                $startRaw = $w['start_at'] ?? ($w['start_date'] ?? '') . ' 00:00:00';
                $endRaw   = $w['end_at']   ?? null;

                $startIst = Carbon::parse($startRaw, 'Asia/Hong_Kong')
                    ->setTimezone('Asia/Kolkata');

                if ($endRaw) {
                    $endIst = Carbon::parse($endRaw, 'Asia/Hong_Kong')
                        ->setTimezone('Asia/Kolkata')
                        ->subMicrosecond();
                } elseif (!empty($w['end_date'])) {
                    $endIst = Carbon::parse($w['end_date'] . ' 00:00:00', 'Asia/Hong_Kong')
                        ->addDay()
                        ->setTimezone('Asia/Kolkata')
                        ->subMicrosecond();
                } else {
                    continue;
                }

                $windows[] = [
                    'week_no'    => (int) $w['week_no'],
                    'start'      => $startIst,
                    'end'        => $endIst,
                    'is_current' => (bool) ($w['is_current'] ?? false),
                    'is_settled' => (bool) ($w['is_settled'] ?? false),
                ];
            }
        }

        usort($windows, fn($a, $b) => $a['week_no'] <=> $b['week_no']);
        return $windows;
    }

    // ============================================================
    // TRANSACTION FETCH HELPERS
    // ============================================================

    /**
     * Read directly from the same Ignite endpoint used by IgniteClient::pointTxs().
     * One outstanding page per BA; bounded concurrency across BAs.
     * No local ledger, report cache, or background jobs.
     */
    private function fetchLivePointTxs(array $baIds, Carbon $start, Carbon $end, ?int $budgetSeconds = null): array
    {
        $started = microtime(true);
        $deadline = $budgetSeconds === null ? null : $started + $budgetSeconds;
        $baIds = array_values(array_unique(array_map('strval', $baIds)));
        if (!$baIds) {
            return ['histories' => [], 'failed' => []];
        }

        $baseUrl = rtrim((string) config('services.ignite.base_url'), '/');
        $apiKey = (string) config('services.ignite.api_key');
        if ($baseUrl === '' || $apiKey === '') {
            throw new \RuntimeException('Ignite API configuration missing.');
        }

        // Same authentication and base URL as the supplied Ignite SDK.
        // Tune with HQ approval; do not send unbounded concurrent requests.
        $concurrency = max(1, min(20, (int) config('services.ignite.commission_concurrency', 10)));
        $client = new Client([
            'timeout' => 30,
            'connect_timeout' => 5,
            'http_errors' => false,
            'allow_redirects' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Accept' => 'application/json',
                'User-Agent' => 'IgniteClient-PHP/1.0',
            ],
        ]);

        Log::info('Commission live Ignite fetch started', [
            'distributors' => count($baIds),
            'concurrency' => $concurrency,
        ]);

        $histories = [];
        $failed = [];
        $calls = 0;

        // The next page must wait for the previous page's cursor.
        // Never stop on an old transaction: Ignite returns rows in ID order.
        $fetchPage = function (string $baId, int $afterId, int $page, array $collected) use (
            &$fetchPage,
            &$calls,
            $client,
            $baseUrl,
            $start,
            $end,
            $deadline
        ): PromiseInterface {
            $remaining = $deadline === null ? 30.0 : $deadline - microtime(true);
            if ($remaining <= 0) {
                return \GuzzleHttp\Promise\Create::rejectionFor(new \RuntimeException('Ignite batch time budget exceeded.'));
            }
            $calls++;
            return $client->getAsync($baseUrl . '/members/getPointTxs', [
                'query' => ['ba_id' => $baId, 'after_id' => $afterId, 'limit' => 500],
                'timeout' => min(30.0, $remaining),
                'connect_timeout' => min(5.0, $remaining),
            ])->then(function (ResponseInterface $response) use (
                &$fetchPage,
                $baId,
                $afterId,
                $page,
                $collected,
                $start,
                $end
            ) {
                $body = json_decode((string) $response->getBody(), true);
                $code = $body['code'] ?? null;
                if ($response->getStatusCode() !== 200 || $code !== ResultCode::OK->value) {
                    throw new \RuntimeException(
                        'Ignite pointTxs failed (HTTP ' . $response->getStatusCode()
                            . ', code ' . (is_int($code) ? $code : 'unknown') . ').'
                    );
                }

                $batch = $body['data']['rows'] ?? null;
                $hasMore = $body['data']['has_more'] ?? null;
                if (!is_array($batch) || !is_bool($hasMore)) {
                    throw new \RuntimeException('Invalid Ignite transaction response.');
                }

                $cursor = $afterId;
                foreach ($batch as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    if ($id <= $cursor || empty($row['created_at']) || !is_string($row['point_type'] ?? null) || !is_string($row['tx_type'] ?? null) || !is_numeric($row['amount'] ?? null) || !is_finite((float) $row['amount'])) {
                        throw new \RuntimeException('Invalid Ignite transaction ID or date.');
                    }
                    $cursor = $id;
                    $dt = Carbon::parse($row['created_at'], 'Asia/Hong_Kong')
                        ->setTimezone('Asia/Kolkata');

                    if ($dt->gte($start) && $dt->lte($end)) {
                        $collected[] = $row;
                    }
                }

                if (!$hasMore) {
                    return $collected;
                }
                if ($cursor <= $afterId || $page >= 200) {
                    throw new \RuntimeException('Ignite pagination incomplete; report not generated.');
                }

                return $fetchPage($baId, $cursor, $page + 1, $collected);
            });
        };

        $requests = function () use ($baIds, $fetchPage) {
            foreach ($baIds as $baId) {
                yield $baId => fn() => $fetchPage($baId, 0, 1, []);
            }
        };

        $pool = new Pool($client, $requests(), [
            'concurrency' => $concurrency,
            'fulfilled' => function ($rows, $baId) use (&$histories) {
                $histories[$baId] = $rows;
            },
            'rejected' => function ($reason, $baId) use (&$failed) {
                // Return controlled errors only; never expose credentials or response bodies.
                $error = $reason instanceof \RuntimeException
                    && (str_starts_with($reason->getMessage(), 'Ignite pointTxs failed (HTTP ')
                        || in_array($reason->getMessage(), [
                            'Invalid Ignite transaction response.',
                            'Ignite batch time budget exceeded.',
                            'Invalid Ignite transaction ID or date.',
                            'Ignite pagination incomplete; report not generated.',
                        ], true))
                    ? $reason->getMessage()
                    : 'Ignite request or transaction parsing failed.';
                $failed[] = ['distributor_id' => $baId, 'error' => $error];
                Log::warning('Commission live Ignite request failed', [
                    'ba_id' => $baId,
                    'error' => $error,
                ]);
            },
        ]);
        $pool->promise()->wait();
        unset($fetchPage);

        Log::info('Commission live Ignite fetch completed', [
            'distributors' => count($baIds),
            'api_calls' => $calls,
            'concurrency' => $concurrency,
            'failed_count' => count($failed),
            'duration_seconds' => round(microtime(true) - $started, 2),
        ]);

        return ['histories' => $histories, 'failed' => $failed];
    }

    private function reportPagination(\Illuminate\Contracts\Pagination\LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total_distributors' => $page->total(),
            'last_page' => $page->lastPage(),
            'has_more' => $page->hasMorePages(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
            'summary_scope' => 'page',
        ];
    }

    private function windowKey(array $win): string
    {
        return $win['start']->format('Y-m-d H:i:s') . '|' . $win['end']->format('Y-m-d H:i:s');
    }

    private function incompleteLiveReport(array $failed): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Commission report incomplete. Some distributors could not be processed.',
            'summary' => ['failed_count' => count($failed)],
            'failed' => $failed,
        ], 503);
    }

    /**
     * Normalize a pointTx row.
     */
    private function normalizeRow(array $row, float $usdRate): array
    {
        $amount    = (float) ($row['amount'] ?? 0);
        $pointType = $row['point_type'] ?? '';
        $isCash    = $pointType === 'cash_bal';

        $amountInr = $isCash ? round($amount * $usdRate, 2) : 0;

        $createdIst = $row['created_at']
            ? Carbon::parse($row['created_at'], 'Asia/Hong_Kong')
            ->setTimezone('Asia/Kolkata')
            ->toDateTimeString()
            : null;

        return [
            'id'          => $row['id'],
            'point_type'  => $pointType,
            'tx_type'     => $row['tx_type'] ?? null,
            'description' => $row['description'] ?? '',
            'amount_usd'  => $amount,
            'amount_inr'  => $amountInr,
            'created_ist' => $createdIst,
        ];
    }

    /**
     * Bucket transactions into weeks.
     * Also tracks gross commission (positive cash_bal with tx_type=comm, excluding withdrawals) per week.
     */
    private function bucketByWeek(array $transactions, array $weekWindows): array
    {
        $buckets = [];

        foreach ($transactions as $tx) {
            $created = $tx['created_at'] ?? null;
            if (!$created) continue;

            try {
                $dt = Carbon::parse($created, 'Asia/Hong_Kong')
                    ->setTimezone('Asia/Kolkata');
            } catch (\Throwable $e) {
                continue;
            }

            $matchedWeek = null;
            foreach ($weekWindows as $win) {
                if ($dt->gte($win['start']) && $dt->lte($win['end'])) {
                    $matchedWeek = $this->windowKey($win);
                    break;
                }
            }

            if ($matchedWeek === null) continue;

            if (!isset($buckets[$matchedWeek])) {
                $buckets[$matchedWeek] = [
                    'tx_count'              => 0,
                    'gross_commission_inr'  => 0,
                ];
            }

            $buckets[$matchedWeek]['tx_count']++;

            $point = $tx['point_type'] ?? '';
            $amt   = (float) ($tx['amount'] ?? 0);

            if (in_array($point, ['cash_bal', 'green_bal', 'yellow_bal', 'blue_bal', 'pv1_bal', 'pv2_bal'], true)) {
                $buckets[$matchedWeek][$point] = ($buckets[$matchedWeek][$point] ?? 0) + $amt;
            }

            // Gross commission = positive cash_bal with tx_type=comm, excluding withdrawals
            if ($point === 'cash_bal') {
                $desc = $tx['description'] ?? '';
                $isWithdrawal = ($desc === 'wd_partner_payout' || str_starts_with($desc, 'wd_'));

                if (!$isWithdrawal && ($tx['tx_type'] ?? null) === 'comm' && $amt > 0) {
                    $usdRate = (float) ($tx['_usd_rate'] ?? 0);
                    $buckets[$matchedWeek]['gross_commission_inr'] += round($amt * $usdRate, 2);
                }
            }
        }

        return $buckets;
    }

    /**
     * Strip trailing numeric suffix from BA id.
     * e.g. "AIA1675197-001" => "AIA1675197"
     *      "AIA-1675197-002" => "AIA-1675197"
     *      "AIA1675197"      => "AIA1675197"   (unchanged)
     *      "AIA1675197-XYZ"  => "AIA1675197-XYZ" (unchanged, not numeric)
     */
    private function stripBaIdSuffix(?string $baId): ?string
    {
        if ($baId === null || $baId === '') {
            return $baId;
        }

        if (preg_match('/^(.*)-(\d+)$/', $baId, $m)) {
            return $m[1];
        }

        return $baId;
    }
}