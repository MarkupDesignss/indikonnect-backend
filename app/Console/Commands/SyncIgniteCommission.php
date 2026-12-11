<?php

namespace App\Console\Commands;

use App\Http\Controllers\API\FinanceCommissionExportController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncIgniteCommission extends Command
{
    protected $signature = 'ignite:sync-commission
        {--year= : Ignite sales year}
        {--week= : Ignite sales week}
        {--batches=3 : Maximum batches per selected week (1-1000)}
        {--refresh : Refresh a completed snapshot; never reset a running scan}';

    protected $description = 'Prepare Ignite commission reports without scanning from the frontend';

    public function handle(FinanceCommissionExportController $controller): int
    {
        $year = $this->option('year');
        $week = $this->option('week');
        $batches = filter_var($this->option('batches'), FILTER_VALIDATE_INT);
        if (($year === null) !== ($week === null) || $batches === false || $batches < 1 || $batches > 1000
            || ($year !== null && (!ctype_digit((string) $year) || !ctype_digit((string) $week)
                || (int) $year < 2020 || (int) $year > 2100 || (int) $week < 1 || (int) $week > 53))
            || ($this->option('refresh') && $year === null)) {
            $this->error('Provide valid --year and --week together; --batches=1..1000. Use --refresh only with explicit year/week.');
            return self::INVALID;
        }
        try {
            $weeks = $year !== null ? [['year' => (int) $year, 'week' => (int) $week]] : $controller->scheduledCommissionWeeks();
        } catch (\Throwable $e) {
            Log::warning('Ignite commission schedule calendar unavailable', ['exception' => get_class($e)]);
            $this->error('Unable to resolve Ignite sales weeks. Check Laravel logs.');
            return self::FAILURE;
        }
        $failed = false;
        foreach ($weeks as $period) {
            try {
                $result = $controller->syncWeeklyCommission($period['year'], $period['week'], $batches, (bool) $this->option('refresh'));
                $this->line(json_encode([
                    'year' => $period['year'], 'week' => $period['week'],
                    'snapshot_id' => $result['snapshot_id'] ?? null,
                    'status' => $result['report_status'] ?? 'unknown',
                    'scan_complete' => $result['scan_complete'] ?? false,
                    'progress' => $result['progress'] ?? null,
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } catch (\Throwable $e) {
                $failed = true;
                Log::warning('Ignite scheduled commission sync failed', $period + ['exception' => get_class($e)]);
                $this->error('Commission sync failed for ' . $period['year'] . '-W' . $period['week'] . '; retained progress will resume on retry.');
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
