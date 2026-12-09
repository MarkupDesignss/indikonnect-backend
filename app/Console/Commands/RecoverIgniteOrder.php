<?php

namespace App\Console\Commands;

use App\Jobs\PostOrderToIgniteJob;
use App\Models\Order;
use App\Models\User;
use App\Sdks\Partner\IgniteClient;
use App\Sdks\Partner\ResultCode;
use App\Services\CheckoutService;
use App\Services\Ignite\CvAllocationPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class RecoverIgniteOrder extends Command
{
    protected $signature = 'ignite:recover-order
        {reference : Local order_reference (not database ID)}
        {--post : Validate, save approved allocation and execute existing posting job}
        {--proof : Read Ignite order and TC balances without planning or writing}
        {--ba= : Independently verified current main BA ID; required with --post}
        {--cv= : Approved TC-001,002,003 CV, e.g. 300,600,300; required to change allocation}
        {--queue-idle : Confirm posting workers/retries and other mutations for this BA/order are quiesced}';

    protected $description = 'Inspect, safely repair and retry a failed whole-order Ignite posting';

    public function handle(IgniteClient $ignite, CvAllocationPlanner $planner, CheckoutService $checkout): int
    {
        $reference = trim((string) $this->argument('reference'));
        $operationLock = null;
        $memberLock = null;
        $operationHeld = false;
        $memberHeld = false;
        $audit = ['order_reference' => $reference];

        try {
            $this->require($reference !== '', 'Order reference is required.');
            $this->require(!($this->option('post') && $this->option('proof')), '--post and --proof are mutually exclusive.');
            $matches = Order::where('order_reference', $reference)->limit(2)->get();
            $this->require($matches->count() === 1, 'Order reference not found or not unique.');
            $order = $matches->first()->load(['user', 'lines.product']);
            $audit['order_id'] = $order->id;
            $ba = trim((string) ($order->user?->distributor_id ?? ''));
            $old = $order->ignite_cv_allocations;
            $old = is_array($old) ? $old : [];

            $this->show('LOCAL ORDER', [
                'id' => $order->id, 'reference' => $reference, 'user_id' => $order->user_id,
                'status' => $order->status, 'order_type' => $order->order_type,
                'confirmed_at' => $order->confirmed_at, 'current_ba' => $ba,
                'saved_ba' => $old['main_ba_id'] ?? null,
                'ignite_order_no' => $order->ignite_order_no,
                'ignite_sync_status' => $order->ignite_sync_status,
                'ignite_sync_error' => $order->ignite_sync_error,
                'saved_cv' => $old['total_cv'] ?? null,
                'saved_allocations' => $old['allocations'] ?? [],
                'saved_extra_tcs' => $order->ignite_extra_tcs,
            ]);

            // The reviewed Dec 8 job uses exactly order_reference as partner_order_ref.
            // Do not deploy for a line-reference job without adapting this lookup.
            $remote = $ignite->getOrder($reference);
            $this->show('IGNITE GET ORDER', $this->orderEvidence($remote));

            if ($this->option('proof')) {
                if ($ba !== '') {
                    $this->show('IGNITE MEMBER DETAILS (lifetime CV)', $this->members($ignite, $ba));
                }
                return $this->accepted($remote) ? self::SUCCESS : self::FAILURE;
            }

            if (($remote['code'] ?? null) === ResultCode::OK->value) {
                $this->warn('Ignite already has this reference. No repost or local changes. Reconcile manually if needed.');
                return $this->accepted($remote) ? self::SUCCESS : self::FAILURE;
            }
            $this->require(($remote['code'] ?? null) === ResultCode::ORDER_NOT_FOUND->value,
                'Ignite absence not confirmed; never retry on timeout or unknown API error.');
            $this->eligible($order);
            $this->require($ba !== '' && !preg_match('/-(002|003)$/', $ba), 'Current distributor ID must be the main BA.');
            $this->require(User::where('distributor_id', $ba)->count() === 1, 'Current BA is not unique locally.');

            $posting = (bool) $this->option('post');
            if ($posting) {
                $this->require((string) $this->option('ba') === $ba, '--ba must equal the independently verified current BA.');
                $this->require((bool) $this->option('queue-idle'), 'Quiesce posting workers, retries and other order/BA mutations; then pass --queue-idle.');
                $operationLock = Cache::lock('ignite:recover-order:' . $order->id, 900);
                $operationHeld = $operationLock->get();
                $this->require($operationHeld, 'Another recovery command is running.');
                // Same key as the reviewed job. Release before dispatchSync to avoid self-deadlock.
                $memberLock = Cache::lock('ignite:alloc:' . $ba, 600);
                $memberHeld = $memberLock->get();
                $this->require($memberHeld, 'Another allocation/posting is running for this BA.');
                $order->refresh()->load(['user', 'lines.product']);
                $this->eligible($order);
                $this->require((string) $order->user?->distributor_id === $ba, 'BA changed during recovery.');
                $old = is_array($order->ignite_cv_allocations) ? $order->ignite_cv_allocations : [];
                $remote = $ignite->getOrder($reference);
                $this->require(($remote['code'] ?? null) === ResultCode::ORDER_NOT_FOUND->value,
                    'Remote order state changed; stop recovery.');
            }

            $members = $this->members($ignite, $ba);
            $this->show('IGNITE MEMBER DETAILS BEFORE (lifetime CV)', $members);
            $plan = $planner->plan($order);
            $this->show('FRESH PLANNER (raw, before original-TC checkout policy)', array_intersect_key($plan, array_flip([
                'main_ba_id', 'total_cv', 'allocations', 'extra_tcs', 'lines', 'leftover', 'validations', 'blocking', 'error', 'skipped_lines'
            ])));
            $this->require(empty($plan['error']) && empty($plan['blocking']) && empty($plan['skipped_lines'])
                && !empty($plan['validations']['sum_match']) && !empty($plan['validations']['sales_week_ok'])
                && !empty($plan['validations']['placed']), 'Planner blocked, sales week invalid, or catalog lines skipped. Investigate; no override.');
            $this->require(($plan['main_ba_id'] ?? null) === $ba, 'Fresh planner BA differs from current BA.');
            $total = $this->cv($plan['total_cv'] ?? null);
            $this->require($total > 0 && $this->cv($plan['leftover'] ?? null) === 0, 'Plan must allocate all positive order CV.');
            if (isset($old['total_cv'])) {
                $this->require($this->cv($old['total_cv']) === $total, 'Saved and live total CV differ. Investigate catalog/order history.');
            }
            if (!empty($old['lines'])) {
                $this->require($this->linesKey($old['lines']) === $this->linesKey($plan['lines'] ?? []),
                    'Saved and live catalog lines differ. Investigate mapping; no automatic repair.');
            }

            $ids = array_column($members, 'ba_id');
            $manual = $this->option('cv');
            if ($manual !== null) {
                $parts = explode(',', (string) $manual);
                $this->require(count($parts) === 3, '--cv must be TC-001,TC-002,TC-003.');
                $amounts = array_map(fn ($v) => $this->cv(trim($v)), $parts);
            } else {
                $this->require(($old['main_ba_id'] ?? null) === $ba,
                    'Missing or stale saved BA. Supply an explicitly approved --cv=001,002,003 after checking ownership.');
                $this->require(empty($order->ignite_extra_tcs), 'Saved extra TC placements require separate review; no automatic change.');
                $amounts = $this->amounts($old['allocations'] ?? [], $ids);
            }
            // Never replace an explicit extra-TC placement through this original-TC-only command.
            $this->require(empty($order->ignite_extra_tcs), 'Existing extra TC placement detected. Use the separate placement workflow.');
            $this->require(array_sum($amounts) === $total, 'Approved allocation must equal live order CV.');

            // Validate current main-account allowance using the planner and live qualification data.
            $mainRequired = 0;
            $qualify = null;
            foreach ($plan['allocations'] ?? [] as $row) {
                if (isset($row['qualify_cv'])) {
                    $q = $this->cv($row['qualify_cv']);
                    $this->require($qualify === null || $qualify === $q, 'Inconsistent qualification CV.');
                    $qualify = $q;
                }
                if (!isset($row['extra_tc']) && $this->canonical((string) ($row['ba_id'] ?? '')) === $this->canonical($ids[0])) {
                    $mainRequired += $this->cv($row['cv'] ?? null);
                }
            }
            $this->require($qualify !== null && $qualify > 0, 'Qualification CV not available in planner.');
            $liveMain = !empty($members[0]['qualified_at']) ? 0 : min($total, max(0, $qualify - $this->cv($members[0]['cv_allocated'])));
            $this->require($mainRequired === $liveMain && $amounts[0] === $liveMain, 'TC-001 allocation is invalid for live qualification state.');
            $need2 = max(0, $qualify - $this->cv($members[1]['cv_allocated']));
            $need3 = max(0, $qualify - $this->cv($members[2]['cv_allocated']));
            if ($total - $liveMain >= $need2 + $need3) {
                $this->require($amounts[1] >= $need2 && $amounts[2] >= $need3, 'TC-002/003 minimum qualification CV not met.');
            } else {
                $this->require($amounts[1] <= $need2 && $amounts[2] <= $need3, 'Cannot assign surplus before original TCs meet qualification CV.');
            }

            $allocations = [];
            foreach ($ids as $i => $id) {
                if ($amounts[$i] > 0) {
                    $allocations[] = ['ba_id' => $id, 'cv' => (string) $amounts[$i]];
                }
            }
            $this->show('APPROVED CANDIDATE', ['main_ba_id' => $ba, 'total_cv' => $total, 'allocations' => $allocations, 'extra_tcs' => []]);
            if (!$posting) {
                $this->info('DRY RUN: No order data changed; no createOrder call made.');
                return self::SUCCESS;
            }

            // Reuse the application's own original-TC validation and persistence path.
            // Roll back if the service writes anything other than the approved allocation.
            DB::transaction(function () use ($order, $ba, $total, $allocations, $amounts, $ids, $checkout, $plan, $old) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $locked->load(['user', 'lines.product']);
                $this->eligible($locked);
                $this->require((string) $locked->user?->distributor_id === $ba, 'BA changed before snapshot save.');
                $this->require(($locked->ignite_cv_allocations ?? []) === ($order->ignite_cv_allocations ?? []), 'Snapshot changed during recovery.');
                $this->require(empty($locked->ignite_extra_tcs), 'Extra TC placement changed during recovery.');
                Log::info('Ignite recovery snapshot before change', [
                    'order_id' => $locked->id, 'reference' => $locked->order_reference,
                    'old_snapshot' => $old, 'approved_allocations' => $allocations,
                ]);
                $checkout->saveValidatedIgniteAllocation($locked, ['allocations' => $allocations, 'extra_tcs' => []]);
                $saved = $locked->refresh()->ignite_cv_allocations;
                $this->require(is_array($saved) && ($saved['main_ba_id'] ?? null) === $ba
                    && $this->cv($saved['total_cv'] ?? null) === $total
                    && $this->cv($saved['leftover'] ?? null) === 0
                    && $this->amounts($saved['allocations'] ?? [], $ids) === $amounts
                    && empty($locked->ignite_extra_tcs)
                    && $this->linesKey($saved['lines'] ?? []) === $this->linesKey($plan['lines'] ?? []),
                    'Checkout validation produced a different snapshot; rolled back.');
            });
            $this->info('Validated snapshot saved.');
            $this->show('SAVED SNAPSHOT', $order->refresh()->ignite_cv_allocations);

            // Existing job obtains the same member lock; never hold it across dispatch.
            $memberLock->release();
            $memberHeld = false;
            $remote = $ignite->getOrder($reference);
            $this->require(($remote['code'] ?? null) === ResultCode::ORDER_NOT_FOUND->value,
                'Remote state changed after snapshot save. Do not repost; reconcile.');
            PostOrderToIgniteJob::dispatchSync($order->id);

            $order->refresh();
            $remote = $ignite->getOrder($reference);
            $evidence = $this->orderEvidence($remote);
            $this->show('IGNITE GET ORDER AFTER', $evidence);
            $local = $order->only(['id', 'order_reference', 'ignite_order_no', 'ignite_sync_status', 'ignite_sync_error', 'commissionable_volume']);
            $this->show('LOCAL RESULT', $local);
            $this->show('IGNITE MEMBER DETAILS AFTER (lifetime CV)', $this->members($ignite, $ba));
            Log::info('Ignite recovery result', $audit + ['local' => $local, 'remote' => $evidence]);
            $this->require($this->accepted($remote) && ($evidence['partner_order_ref'] ?? null) === $reference
                && $this->cv($evidence['total_cv'] ?? null) === $total
                && $order->ignite_sync_status === 'posted' && $order->ignite_order_no === ($evidence['order_no'] ?? null),
                'Posting not fully verified. Inspect the API and local result; do not blindly retry.');
            $this->info('SUCCESS: Ignite accepted this reference, CV matches, and local order is posted.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if ($this->option('post')) {
                Log::warning('Ignite recovery stopped', $audit + ['error' => $e->getMessage()]);
            }
            return self::FAILURE;
        } finally {
            if ($memberHeld) { $memberLock?->release(); }
            if ($operationHeld) { $operationLock?->release(); }
        }
    }

    private function eligible(Order $order): void
    {
        $this->require($order->order_type === 'distributor' && $order->status === 'confirmed'
            && !empty($order->confirmed_at) && $order->user && $order->user->is_registered,
            'Only confirmed distributor orders of registered users are supported.');
        $this->require($order->ignite_sync_status === 'failed' && empty($order->ignite_order_no),
            'Only failed orders without an Ignite order number can be retried.');
        $this->require(empty($order->refunded_at) && empty($order->is_replacement) && empty($order->parent_order_id),
            'Refunded/replacement/child orders require separate review.');
        foreach ($order->lines as $line) {
            $this->require(empty($line->ignite_order_no) && $line->ignite_sync_status !== 'posted',
                'At least one line is already posted. No whole-order retry.');
        }
    }

    private function members(IgniteClient $ignite, string $ba): array
    {
        $base = preg_replace('/-001$/', '', $ba);
        $result = [];
        foreach ([$ba, $base . '-002', $base . '-003'] as $requested) {
            $res = $ignite->memberDetails($requested);
            $data = $res['data'] ?? [];
            $this->require(($res['code'] ?? null) === ResultCode::OK->value
                && $this->canonical((string) ($data['ba_id'] ?? '')) === $this->canonical($requested)
                && isset($data['member_id'], $data['cv_allocated']), 'Unable to verify Ignite TC: ' . $requested);
            $result[] = [
                'ba_id' => $data['ba_id'], 'code' => $res['code'], 'member_id' => $data['member_id'],
                'cv_allocated' => $data['cv_allocated'], 'qualified_at' => $data['qualified_at'] ?? null,
                'membership_status' => $data['membership_status'] ?? null,
            ];
        }
        $this->require(count(array_unique(array_column($result, 'member_id'))) === 3, 'Tracking centres are not distinct.');
        return $result;
    }

    private function amounts(array $rows, array $ids): array
    {
        $keys = array_map(fn ($id) => $this->canonical($id), $ids);
        $amounts = [0, 0, 0];
        $seen = [];
        foreach ($rows as $row) {
            $this->require(!isset($row['extra_tc']), 'Extra TC allocations require separate review.');
            $index = array_search($this->canonical((string) ($row['ba_id'] ?? '')), $keys, true);
            $this->require($index !== false && !isset($seen[$index]), 'Invalid or duplicate allocation BA.');
            $seen[$index] = true;
            $amounts[$index] = $this->cv($row['cv'] ?? null);
        }
        return $amounts;
    }

    private function canonical(string $ba): string
    {
        return preg_replace('/-001$/', '', strtoupper(trim($ba)));
    }

    // Current checkout uses integer CV. Reject fractions rather than round them.
    private function cv(mixed $value): int
    {
        $this->require(is_numeric($value) && is_finite((float) $value) && (float) $value >= 0
            && (float) $value <= 1000000000000 && floor((float) $value) === (float) $value,
            'Invalid or non-integer CV. Manual investigation required.');
        return (int) $value;
    }

    private function linesKey(array $lines): array
    {
        $keys = [];
        foreach ($lines as $row) {
            $this->require(isset($row['product_id'], $row['qty'], $row['catalog_item_id']), 'Incomplete catalog line.');
            $keys[] = (int) $row['product_id'] . ':' . (int) $row['qty'] . ':' . (int) $row['catalog_item_id'];
        }
        sort($keys, SORT_STRING);
        $this->require(!empty($keys), 'No catalog lines.');
        return $keys;
    }

    private function orderEvidence(array $res): array
    {
        $data = $res['data'] ?? [];
        return ['code' => $res['code'] ?? null, 'message' => $res['msg'] ?? $res['message'] ?? null]
            + array_intersect_key(is_array($data) ? $data : [], array_flip([
                'order_no', 'partner_order_ref', 'ba_id', 'status', 'total_cv', 'allocations', 'lines',
                'extra_tcs', 'sales_week', 'settlement_week', 'payout_date', 'price_basis'
            ]));
    }

    private function accepted(array $res): bool
    {
        return ($res['code'] ?? null) === ResultCode::OK->value
            && ($res['data']['status'] ?? null) === 'accepted' && !empty($res['data']['order_no']);
    }

    private function require(bool $condition, string $message): void
    {
        if (!$condition) { throw new RuntimeException($message); }
    }

    private function show(string $title, array $data): void
    {
        $this->line($title . ':');
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}
