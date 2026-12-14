<?php

namespace App\Services\Identity;

use Illuminate\Support\Facades\DB;

/** Storage readiness only. Never writes evidence or changes a user's access. */
final class ManualEvidenceStorage
{
    private const TABLE = 'idk_manual_verified_evidence';
    private const COLUMNS = [
        'user_id', 'issuer', 'evidence_id', 'application_ref', 'payload_hash',
        'pan_fingerprint', 'bank_fingerprint', 'personal_fingerprint',
        'aadhaar_last4', 'location_fingerprint', 'documents_verified_at',
        'bank_verified_at', 'approved_at', 'approved_by', 'created_at', 'updated_at',
    ];

    public static function readinessReport(): array
    {
        $checks = [
            'trusted_issuer_configured' => ManualVerification::configurationReady(),
            'evidence_table_transactional' => false,
            'evidence_columns_present' => false,
            'unique_user_evidence' => false,
            'unique_issuer_evidence_id' => false,
        ];
        try {
            $db = DB::connection();
            $table = $db->getTablePrefix() . self::TABLE;
            $tables = $db->select('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table], false);
            $checks['evidence_table_transactional'] = count($tables) === 1 && strcasecmp((string) $tables[0]->engine, 'InnoDB') === 0;
            $columns = $db->select('SELECT COLUMN_NAME AS col FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table], false);
            $checks['evidence_columns_present'] = array_diff(self::COLUMNS, array_map(static fn ($r) => $r->col, $columns)) === [];
            $rows = $db->select('SELECT INDEX_NAME AS idx, COLUMN_NAME AS col, SUB_PART AS sub_part, NON_UNIQUE AS non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table], false);
            $indexes = [];
            foreach ($rows as $row) $indexes[$row->idx][] = $row;
            foreach ($indexes as $parts) {
                foreach ($parts as $part) {
                    if ((int) $part->non_unique !== 0 || $part->sub_part !== null) continue 2;
                }
                $names = array_map(static fn ($part) => $part->col, $parts);
                if ($names === ['user_id']) $checks['unique_user_evidence'] = true;
                if ($names === ['issuer', 'evidence_id'] || $names === ['evidence_id', 'issuer']) $checks['unique_issuer_evidence_id'] = true;
            }
        } catch (\Throwable $e) {
            // Fail closed; do not reveal connection details, bindings or credentials.
            foreach (array_keys($checks) as $key) {
                if ($key !== 'trusted_issuer_configured') $checks[$key] = false;
            }
        }
        return ['ready' => !in_array(false, $checks, true), 'checks' => $checks];
    }

    public static function ready(): void
    {
        if (!self::readinessReport()['ready']) {
            DigiLockerClient::fail('Manual KYC evidence storage or trusted verification issuer is not ready.', 503);
        }
    }
}
