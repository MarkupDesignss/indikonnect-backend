<?php

namespace App\Console\Commands;

use App\Services\Identity\DigiLockerClient;
use App\Services\Identity\ManualEvidenceStorage;
use Illuminate\Console\Command;

final class ManualKycStorageDoctor extends Command
{
    protected $signature = 'kyc:manual-storage-doctor';
    protected $description = 'Read-only manual identity evidence and issuer readiness checks';

    public function handle(): int
    {
        $manual = ManualEvidenceStorage::readinessReport();
        $identity = app(DigiLockerClient::class)->readinessReport();
        $rows = [];
        foreach (['manual' => $manual, 'identity' => $identity] as $scope => $report) {
            foreach ($report['checks'] as $check => $ok) {
                $rows[] = [$scope, $check, $ok ? 'PASS' : 'NOT READY'];
            }
        }
        $this->table(['Scope', 'Check', 'Result'], $rows);
        $ready = $manual['ready'] && $identity['ready'];
        $this->line($ready ? 'Storage checks passed. Individual verification and approval still required.' : 'Not ready. Do not enable enrollment until all checks pass.');
        return $ready ? self::SUCCESS : self::FAILURE;
    }
}
