<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class RegistrationCleanup extends Command
{
    protected $signature = 'registration:cleanup
                            {--minutes=30}
                            {--user-id= : Restrict cleanup to one user ID}
                            {--discard-manual-application : Explicitly discard an old unverified manual application for the targeted user}
                            {--discard-verified-application : Release KYC claims for a specifically targeted abandoned DigiLocker registration}
                            {--confirm-no-ignite-ba : Confirm that HQ reconciled ownership and no BA was issued or reserved, and that KYC release is authorized}
                            {--dry-run}
                            {--apply}';

    protected $description =
        'Cleanup expired incomplete distributor registrations';

    public function handle(): int
    {
        $minutes = filter_var($this->option('minutes'), FILTER_VALIDATE_INT);
        if ($minutes === false) {
            $this->error('Invalid --minutes value. Separate command options with spaces.');
            return self::FAILURE;
        }

        if ($minutes < 30) {
            $this->error('Minimum cleanup duration is 30 minutes.');

            return self::FAILURE;
        }

        $target = $this->option('user-id');
        $targetId = null;
        if ($target !== null) {
            $targetId = filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($targetId === false) {
                $this->error('Invalid --user-id. Use a positive integer.');
                return self::FAILURE;
            }
        }

        $discardManual = (bool) $this->option('discard-manual-application');
        if ($discardManual && $targetId === null) {
            $this->error('--discard-manual-application requires --user-id.');
            return self::FAILURE;
        }

        $discardVerified = (bool) $this->option('discard-verified-application');
        if ($discardVerified && ($targetId === null || $discardManual)) {
            $this->error('Verified application discard requires --user-id and cannot be combined with manual application discard.');
            return self::FAILURE;
        }
        if ($discardVerified && $this->option('apply') && !$this->option('dry-run')
            && !$this->option('confirm-no-ignite-ba')) {
            $this->error('Before applying, confirm with HQ that there is no existing or issued BA, no pending provisioning, and that KYC release is authorized. Then use --confirm-no-ignite-ba.');
            return self::FAILURE;
        }
        if ($this->option('confirm-no-ignite-ba') && !$discardVerified) {
            $this->error('--confirm-no-ignite-ba requires --discard-verified-application.');
            return self::FAILURE;
        }

        $now = now();
        $cutoff = $now->copy()->subMinutes($minutes);

        $dryRun = $this->option('dry-run')
            || !$this->option('apply');

        /*
        |--------------------------------------------------------------------------
        | Required tables
        |--------------------------------------------------------------------------
        */

        $requiredTables = [
            'users',
            'distributor_profiles',
            'registration_manual_application_details',
            'registration_manual_kyc_reviews',
            'registration_pending_applications',
            'ignite_registration_states',
            'ignite_registration_legacy_identities',
            'idk_kyc_claims',
            'idk_kyc_evidence',
            'idk_digilocker_sessions',
            'idk_manual_verified_evidence',
            'orders',
        ];

        foreach ($requiredTables as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Required table missing: {$table}");

                return self::FAILURE;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Protect existing BA ownership and verified identities
        |--------------------------------------------------------------------------
        */

        $protectedTables = [
            'ignite_registration_legacy_identities',
            'legacy_import_customers_bas',
            'idk_kyc_claims',
            'idk_kyc_evidence',
            'idk_manual_verified_evidence',
            'consent_records',
            'orders',
        ];

        // Only a specifically authorized targeted discard can release DigiLocker claims.
        // Manual verified evidence, legacy identities, orders and other guards stay protected.
        $verifiedDiscardTables = $discardVerified ? ['idk_kyc_evidence', 'idk_kyc_claims'] : [];
        $protectedTables = array_values(array_diff($protectedTables, $verifiedDiscardTables));
        if ($discardVerified && (!Schema::hasColumns('idk_kyc_evidence', ['user_id', 'session_id'])
            || !Schema::hasColumn('idk_kyc_claims', 'user_id')
            || !Schema::hasColumn('registration_pending_applications', 'ignite_provision_requested_at'))) {
            $this->error('Cannot verify identity links or provisioning status for targeted KYC release.');
            return self::FAILURE;
        }

        $availableProtectedTables = [];

        foreach ($protectedTables as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            if (!Schema::hasColumn($table, 'user_id')) {
                $this->error(
                    "Unable to verify protection for {$table}"
                );

                return self::FAILURE;
            }

            $availableProtectedTables[] = $table;
        }

        if (!Schema::hasColumn('users', 'manual_review_application_ref')) {
            $this->error('Cannot verify users.manual_review_application_ref.');
            return self::FAILURE;
        }

        // These tables may contain drafts, but are checked row-by-row before deletion.
        $draftColumns = [
            'idk_digilocker_sessions' => ['user_id', 'state', 'expires_at', 'updated_at'],
            'ignite_registration_states' => ['user_id', 'approved_ba_id', 'issued_ba_id', 'attempt_status', 'attempt_ref', 'attempt_payload', 'attempt_identity_hash', 'approved_identity_hash', 'updated_at'],
            'registration_pending_applications' => ['user_id', 'submitted_at', 'acknowledgement_version'],
            'distributor_profiles' => ['user_id', 'registration_completed', 'aadhaar_verified', 'pan_verified', 'bank_verified', 'kyc_status', 'application_status', 'updated_at'],
            'registration_manual_application_details' => ['user_id', 'submitted_at', 'updated_at'],
            'registration_manual_kyc_reviews' => ['user_id', 'state', 'updated_at'],
        ];
        foreach ($draftColumns as $table => $columns) {
            if (!Schema::hasColumns($table, $columns)) {
                $this->error("Cannot verify required columns for {$table}.");
                return self::FAILURE;
            }
        }

        // An explicit discard must be able to rule out a provisioning request.
        if ($discardManual && !Schema::hasColumn('registration_pending_applications', 'ignite_provision_requested_at')) {
            $this->error('Cannot discard a submitted receipt: Ignite provisioning marker column is missing. Reconcile with HQ first.');
            return self::FAILURE;
        }

        // Use model mapping instead of assuming the role pivot table name.
        $relatedTables = [];
        foreach (array_unique([
            (new \App\Models\RoleUser())->getTable(),
            'user_notification_settings',
        ]) as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            if (!Schema::hasColumn($table, 'user_id')) {
                $this->error("Cannot verify user mapping for {$table}.");
                return self::FAILURE;
            }
            $relatedTables[] = $table;
        }
        $hasTokens = Schema::hasTable('personal_access_tokens');
        if ($hasTokens && !Schema::hasColumns('personal_access_tokens', ['tokenable_id', 'tokenable_type'])) {
            $this->error('Cannot verify personal_access_tokens owner mapping.');
            return self::FAILURE;
        }
        $tokenTypes = array_unique([(new \App\Models\User())->getMorphClass(), \App\Models\User::class]);
        $hasRefreshTokens = Schema::hasTable('refresh_tokens');
        if ($hasRefreshTokens && !Schema::hasColumn('refresh_tokens', 'user_id')) {
            $this->error('Cannot verify refresh_tokens owner mapping.');
            return self::FAILURE;
        }
        $tokenTables = array_merge($hasTokens ? ['personal_access_tokens'] : [],
            $hasRefreshTokens ? ['refresh_tokens'] : []);
        // Inspect all potential deletion tables up front. Optional related tables
        // using a nontransactional engine are preserved, not silently ignored.
        $coreCleanupTables = array_merge(['users'], array_keys($draftColumns), $verifiedDiscardTables);
        $candidateTables = array_values(array_unique(array_merge($coreCleanupTables, $relatedTables, $tokenTables)));
        $engines = DB::table('information_schema.TABLES')->useWritePdo()
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', $candidateTables)
            ->selectRaw('TABLE_NAME AS table_name, ENGINE AS engine')
            ->pluck('engine', 'table_name');

        foreach ($coreCleanupTables as $table) {
            if (strtolower((string) $engines->get($table)) !== 'innodb') {
                $this->error("Core cleanup table requires InnoDB: {$table} (engine: "
                    . ($engines->get($table) ?: 'unknown') . ')');
                return self::FAILURE;
            }
        }

        $readOnlyProtectedTables = [];
        $transactionalRelatedTables = [];
        foreach ($relatedTables as $table) {
            $engine = strtolower((string) $engines->get($table));
            if ($engine === 'innodb') {
                $transactionalRelatedTables[] = $table;
                continue;
            }
            $availableProtectedTables[] = $table;
            $readOnlyProtectedTables[] = $table;
            $this->warn("{$table} excluded from cleanup (engine: "
                . ($engines->get($table) ?: 'unknown')
                . '); users with linked records will be skipped.');
        }
        $relatedTables = $transactionalRelatedTables;
        $availableProtectedTables = array_values(array_unique($availableProtectedTables));
        // Token existence alone does not disqualify an abandoned draft.
        // MyISAM revocations cannot be rolled back: perform them last, after
        // all transactional deletions have succeeded, before commit.
        $nonTransactionalTokens = [];
        foreach ($tokenTables as $table) {
            $engine = strtolower((string) $engines->get($table));
            if ($engine === 'innodb') {
                continue;
            }
            if ($engine !== 'myisam') {
                $this->error("Unsupported token table engine: {$table} ({$engine})");
                return self::FAILURE;
            }
            $nonTransactionalTokens[] = $table;
            $this->warn("{$table}: MyISAM token revocation is not rollbackable.");
        }
        $cleanupTables = array_values(array_unique(array_merge($coreCleanupTables, $relatedTables, $tokenTables)));

        // Preserve records in unhandled tables referencing users.id, including
        // ON DELETE CASCADE / SET NULL relationships. Never disable foreign keys.
        $otherUserReferences = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->useWritePdo()->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereRaw('REFERENCED_TABLE_SCHEMA = DATABASE()')
            ->where('REFERENCED_TABLE_NAME', 'users')
            ->where('REFERENCED_COLUMN_NAME', 'id')
            ->whereNotIn('TABLE_NAME', $cleanupTables)
            ->selectRaw('TABLE_NAME AS table_name, COLUMN_NAME AS column_name')->distinct()->get();

        // Also protect unhandled foreign-key dependents of child rows, not
        // just direct references to users.id.
        $otherChildReferences = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->useWritePdo()->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereRaw('REFERENCED_TABLE_SCHEMA = DATABASE()')
            ->whereIn('REFERENCED_TABLE_NAME', array_values(array_diff($cleanupTables, ['users'])))
            ->whereNotIn('TABLE_NAME', $cleanupTables)
            ->selectRaw('TABLE_NAME AS table_name, COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS parent_table, REFERENCED_COLUMN_NAME AS parent_column')
            ->distinct()->get();

        $approvedIdentities = config(
            'services.ignite.verified_existing_ba_identities',
            []
        );

        /*
        |--------------------------------------------------------------------------
        | Eligible incomplete distributor registrations
        |--------------------------------------------------------------------------
        */

        $query = DB::table('users')
            ->useWritePdo()
            ->where('account_type', 'distributor')
            ->where('is_registered', 0)
            ->where('is_active', 1)
            ->where(function ($q) {
                $q->whereNull('signup_completed')
                    ->orWhere('signup_completed', 0);
            })
            ->where(function ($q) {
                $q->whereNull('distributor_id')
                    ->orWhereRaw("TRIM(distributor_id) = ''");
            })
            ->whereNull('registration_completed_at')
            // Manual review references are checked inside the transaction.
            ->where('updated_at', '<', $cutoff)
            ->where(function ($q) use ($now) {
                $q->whereNull('otp_expires_at')
                    ->orWhere('otp_expires_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('email_otp_expires_at')
                    ->orWhere('email_otp_expires_at', '<=', $now);
            });

        if (is_array($approvedIdentities)
            && !empty($approvedIdentities)) {
            $query->whereNotIn(
                'users.id',
                array_keys($approvedIdentities)
            );
        }

        // Explicit targeting retains all base eligibility and ownership guards.
        if ($targetId !== null) {
            $query->where('users.id', $targetId);
            $this->info("Target user: {$targetId}");
            if (!(clone $query)->exists()) {
                $targetUser = DB::table('users')->useWritePdo()->where('id', $targetId)->first();
                if (!$targetUser) {
                    $this->info("User {$targetId} does not exist in users.");
                    return self::SUCCESS;
                }
                $reasons = [];
                if ($targetUser->account_type !== 'distributor') $reasons[] = 'not a distributor';
                if ((string) $targetUser->is_registered !== '0') $reasons[] = 'registered or unknown registration flag';
                if ((string) $targetUser->is_active !== '1') $reasons[] = 'inactive account';
                if (!in_array($targetUser->signup_completed, [null, 0, '0'], true)) $reasons[] = 'signup completed or unknown flag';
                if (trim((string) $targetUser->distributor_id) !== '') $reasons[] = 'assigned distributor ID';
                if ($targetUser->registration_completed_at !== null) $reasons[] = 'completed registration timestamp';
                if (!$this->isStale((object) ['updated_at' => $targetUser->updated_at], $cutoff)) $reasons[] = 'recent or unknown last activity';
                foreach (['otp_expires_at', 'email_otp_expires_at'] as $field) {
                    if ($targetUser->{$field} !== null && \Carbon\Carbon::parse($targetUser->{$field})->gt($now)) $reasons[] = "active {$field}";
                }
                if (is_array($approvedIdentities) && array_key_exists($targetId, $approvedIdentities)) $reasons[] = 'configured existing BA ownership';
                $this->warn("Skipped {$targetId}: " . ($reasons ? implode('; ', $reasons) : 'base eligibility condition not met'));
                return self::FAILURE;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Cleanup counters
        |--------------------------------------------------------------------------
        */

        $stats = [
            'eligible' => 0,
            'skipped' => 0,
            'failed' => 0,
            'users' => 0,
            'distributor_profiles' => 0,
            'registration_manual_application_details' => 0,
            'registration_manual_kyc_reviews' => 0,
        ];

        foreach ($cleanupTables as $table) {
            $stats[$table] = 0;
        }

        $this->info('========================================');
        $this->info('Cleanup started at: ' . now());
        $this->info('Cutoff time: ' . $cutoff);
        $this->info('Mode: ' . ($dryRun ? 'DRY RUN' : 'APPLY'));
        if ($discardManual) {
            $this->warn("Explicit manual application discard requested for user {$targetId}; ownership and evidence guards remain active.");
        }

        if ($discardVerified) {
            $this->warn("Targeted DigiLocker KYC release for user {$targetId}; manual evidence, existing BA, Ignite attempt, submission and order guards remain active.");
        }

        /*
        |--------------------------------------------------------------------------
        | Process users in batches
        |--------------------------------------------------------------------------
        */

        (clone $query)->select('users.id')
            ->chunkById(100, function ($users) use (
                $query,
                $cutoff,
                $dryRun,
                $availableProtectedTables,
                $relatedTables, $hasTokens, $tokenTypes, $otherUserReferences, $otherChildReferences,
                $readOnlyProtectedTables, $hasRefreshTokens, $nonTransactionalTokens, $discardManual, $discardVerified, &$stats
            ) {
                foreach ($users as $candidate) {

                    $userId = (int) $candidate->id;

                    /*
                    |--------------------------------------------------------------------------
                    | Use the same KYC lock as AuthController
                    |--------------------------------------------------------------------------
                    */

                    $lockKey = 'idk:kyc:' . substr(
                        hash_hmac(
                            'sha256',
                            'user:' . $userId,
                            (string) config('app.key')
                        ),
                        0,
                        48
                    );

                    $locked = false;
                    $accountLock = null;
                    $accountLocked = false;
                    $cleanupPhase = 'acquire locks';

                    try {
                        // Match the portal account lock used by login/recovery paths.
                        $accountLock = Cache::lock('idk:portal:account:' . $userId, 120);
                        $accountLocked = $accountLock->get();
                        if (!$accountLocked) {
                            $stats['skipped']++;
                            $this->line("Skipped {$userId}: account busy");
                            continue;
                        }
                        $lock = DB::connection()->selectOne(
                            'SELECT GET_LOCK(?, 0) AS acquired',
                            [$lockKey],
                            false
                        );

                        $locked = (int) ($lock->acquired ?? 0) === 1;

                        if (!$locked) {
                            $stats['skipped']++;
                            $this->line("Skipped {$userId}: KYC lock busy");
                            continue;
                        }

                        $cleanupPhase = 'transaction and eligibility checks';
                        $result = DB::transaction(function () use (
                            $userId,
                            $query,
                            $cutoff,
                            $dryRun,
                            $availableProtectedTables,
                            $relatedTables, $hasTokens, $tokenTypes, $otherUserReferences, $otherChildReferences,
                            $readOnlyProtectedTables, $hasRefreshTokens, $nonTransactionalTokens, $discardManual, $discardVerified, &$cleanupPhase
                        ) {

                            /*
                            |--------------------------------------------------------------------------
                            | Recheck eligibility before deleting
                            |--------------------------------------------------------------------------
                            */

                            $user = (clone $query)
                                ->select('users.*')
                                ->where('users.id', $userId)
                                ->lockForUpdate()
                                ->first();

                            if (!$user) {
                                $this->line("Skipped {$userId}: eligibility changed before transaction");
                                return null;
                            }

                            foreach ($availableProtectedTables as $table) {
                                $protectedQuery = DB::table($table)->useWritePdo()
                                    ->where('user_id', $userId);

                                // Excluded nontransactional tables are checked read-only.
                                $protected = in_array($table, $readOnlyProtectedTables, true)
                                    ? $protectedQuery->first(['user_id'])
                                    : $protectedQuery->lockForUpdate()->first(['user_id']);

                                if ($protected) {
                                    $this->line("Skipped {$userId}: protected {$table}");
                                    return null;
                                }
                            }

                            foreach ($otherUserReferences as $reference) {
                                if (DB::table($reference->table_name)
                                    ->where($reference->column_name, $userId)
                                    ->lockForUpdate()->first([$reference->column_name])) {
                                    $this->line("Skipped {$userId}: linked {$reference->table_name}");
                                    return null;
                                }
                            }

                            // An expired session is not necessarily unverified.
                            $sessions = DB::table('idk_digilocker_sessions')
                                ->where('user_id', $userId)->lockForUpdate()->get();
                            $allowedSessionStates = ['created', 'failed', 'expired', 'superseded'];
                            if ($discardVerified) {
                                $allowedSessionStates[] = 'verified';
                            }
                            foreach ($sessions as $session) {
                                if (!in_array($session->state, $allowedSessionStates, true)
                                    || empty($session->expires_at)
                                    || \Carbon\Carbon::parse($session->expires_at)->gt(now())
                                    || !$this->isStale($session, $cutoff)) {
                                    $this->line("Skipped {$userId}: active, verified or unknown DigiLocker session");
                                    return null;
                                }
                            }

                            $verifiedEvidence = collect();
                            $verifiedClaims = collect();
                            if ($discardVerified) {
                                $verifiedEvidence = DB::table('idk_kyc_evidence')
                                    ->where('user_id', $userId)->lockForUpdate()->get();
                                $verifiedClaims = DB::table('idk_kyc_claims')
                                    ->where('user_id', $userId)->lockForUpdate()->get();
                                if ($verifiedEvidence->isEmpty() || $verifiedClaims->isEmpty()) {
                                    $this->line("Skipped {$userId}: targeted KYC release requires existing DigiLocker evidence and claims");
                                    return null;
                                }
                                $verifiedSessionIds = $sessions->where('state', 'verified')->pluck('id')->map(fn ($id) => (string) $id)->all();
                                foreach ($verifiedEvidence as $evidence) {
                                    if (!$this->isStale($evidence, $cutoff)
                                        || !in_array((string) $evidence->session_id, $verifiedSessionIds, true)) {
                                        $this->line("Skipped {$userId}: recent or unmatched verified evidence");
                                        return null;
                                    }
                                }
                                foreach ($verifiedClaims as $claim) {
                                    // The verified evidence, user and profile also have mandatory staleness checks.
                                    if ((!empty($claim->updated_at) || !empty($claim->created_at)) && !$this->isStale($claim, $cutoff)) {
                                        $this->line("Skipped {$userId}: recent KYC claim");
                                        return null;
                                    }
                                }
                                if (DB::table('idk_kyc_evidence')->whereIn('session_id', $sessions->pluck('id')->all())
                                    ->where(function ($q) use ($userId) {
                                        $q->where('user_id', '<>', $userId)->orWhereNull('user_id');
                                    })->lockForUpdate()->first(['session_id'])) {
                                    $this->line("Skipped {$userId}: DigiLocker session has another owner's evidence");
                                    return null;
                                }
                            }

                            // Only an empty state is a draft. Keep even refused
                            // remote attempts until HQ reconciliation is complete.
                            $igniteStates = DB::table('ignite_registration_states')
                                ->where('user_id', $userId)->lockForUpdate()->get();
                            foreach ($igniteStates as $state) {
                                if (trim((string) $state->attempt_status) !== ''
                                    || !$this->isStale($state, $cutoff)) {
                                    $this->line("Skipped {$userId}: Ignite attempt or recent state");
                                    return null;
                                }
                                foreach (['approved_ba_id', 'issued_ba_id', 'attempt_ref', 'attempt_payload',
                                    'attempt_identity_hash', 'approved_identity_hash'] as $field) {
                                    if (trim((string) $state->{$field}) !== '') {
                                        $this->line("Skipped {$userId}: Ignite ownership or attempt evidence");
                                        return null;
                                    }
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Distributor profiles
                            |--------------------------------------------------------------------------
                            */

                            $profiles = DB::table('distributor_profiles')
                                ->where('user_id', $userId)
                                ->lockForUpdate()
                                ->get();

                            if ($discardVerified && $profiles->isEmpty()) {
                                $this->line("Skipped {$userId}: missing distributor profile");
                                return null;
                            }
                            foreach ($profiles as $profile) {

                                if (
                                    !empty($profile->registration_completed)
                                    || (!$discardVerified && (
                                        !empty($profile->aadhaar_verified)
                                        || !empty($profile->pan_verified)
                                        || !empty($profile->bank_verified)
                                        || !empty($profile->aadhaar_hash)
                                        || !empty($profile->pan_hash)
                                        || !empty($profile->encrypted_aadhaar)
                                        || !empty($profile->encrypted_pan)
                                    ))
                                    || !in_array(
                                        strtolower((string) $profile->kyc_status),
                                        ['', 'pending', 'draft'],
                                        true
                                    )
                                    || !in_array(
                                        strtolower((string) $profile->application_status),
                                        ['', 'pending', 'draft'],
                                        true
                                    )
                                    || empty($profile->updated_at)
                                    || \Carbon\Carbon::parse(
                                        $profile->updated_at
                                    )->gte($cutoff)
                                ) {
                                    $this->line("Skipped {$userId}: verified or recent distributor profile");
                                    return null;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Pending bank and location submissions
                            |--------------------------------------------------------------------------
                            */

                            $applications = DB::table(
                                'registration_manual_application_details'
                            )
                                ->where('user_id', $userId)
                                ->lockForUpdate()
                                ->get();

                            // The manual discard option is limited to an existing stale
                            // application and a locally unverified draft profile. All
                            // profile, evidence and Ignite checks remain. Receipts are checked below.
                            $allowManualDiscard = $discardManual
                                && $applications->isNotEmpty()
                                && $profiles->isNotEmpty()
                                && $profiles->every(static function ($profile) {
                                    return strtolower((string) $profile->application_status) === 'draft'
                                        && in_array(strtolower((string) $profile->kyc_status), ['', 'pending', 'draft'], true);
                                });
                            if ($discardManual && !$allowManualDiscard) {
                                $this->line("Skipped {$userId}: manual discard requires an existing unverified draft profile and application");
                                return null;
                            }

                            foreach ($applications as $application) {

                                // Default cron still protects all submitted applications.
                                if (
                                    (!empty($application->submitted_at)
                                        && (!$allowManualDiscard || !\Carbon\Carbon::parse($application->submitted_at)->lt($cutoff)))
                                    || empty($application->updated_at)
                                    || \Carbon\Carbon::parse(
                                        $application->updated_at
                                    )->gte($cutoff)
                                ) {
                                    $this->line("Skipped {$userId}: submitted or recent manual application");
                                    return null;
                                }
                            }

                            // Ordinary cron preserves submitted receipts. A targeted,
                            // confirmed manual discard may remove an old receipt for an
                            // unverified draft, but never one with provisioning requested.
                            $receipts = DB::table('registration_pending_applications')
                                ->where('user_id', $userId)->lockForUpdate()->get();
                            foreach ($receipts as $receipt) {
                                if (!empty($receipt->ignite_provision_requested_at)) {
                                    $this->line("Skipped {$userId}: Ignite provisioning already requested; reconcile BA ownership with HQ");
                                    return null;
                                }
                                $hasSubmission = !empty($receipt->submitted_at)
                                    || !empty($receipt->acknowledgement_version);
                                if ($allowManualDiscard && $hasSubmission) {
                                    // Some receipt tables have no created_at/updated_at.
                                    // submitted_at is then the receipt's last known activity.
                                    $lastActivity = $receipt->updated_at ?? $receipt->created_at ?? $receipt->submitted_at ?? null;
                                    if ($receipt->acknowledgement_version !== 'pending-application-v2'
                                        || empty($receipt->submitted_at)
                                        || !\Carbon\Carbon::parse($receipt->submitted_at)->lt($cutoff)
                                        || empty($lastActivity)
                                        || !\Carbon\Carbon::parse($lastActivity)->lt($cutoff)
                                        || !$applications->contains(static function ($application) use ($receipt) {
                                            return !empty($application->submitted_at)
                                                && abs(\Carbon\Carbon::parse($application->submitted_at)->getTimestamp()
                                                    - \Carbon\Carbon::parse($receipt->submitted_at)->getTimestamp()) <= 5;
                                        })) {
                                        $this->line("Skipped {$userId}: recent, unknown or unmatched submitted application receipt");
                                        return null;
                                    }
                                    $this->warn("User {$userId}: old submitted receipt matched to manual draft; no Ignite provisioning request recorded.");
                                    continue;
                                }
                                if ($hasSubmission || !$this->isStale($receipt, $cutoff)) {
                                    $this->line("Skipped {$userId}: submitted or unconfirmed application receipt");
                                    return null;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Manual KYC review drafts
                            |--------------------------------------------------------------------------
                            */

                            $reviews = DB::table(
                                'registration_manual_kyc_reviews'
                            )
                                ->where('user_id', $userId)
                                ->lockForUpdate()
                                ->get();

                            // A reference alone is not a completed application.
                            // Require a recoverable local draft before allowing cleanup.
                            // All prior ownership, evidence, profile, and receipt guards
                            // still apply. Only an explicitly targeted draft discard
                            // may proceed without a local review row.
                            if (trim((string) $user->manual_review_application_ref) !== ''
                                && $reviews->isEmpty() && !$allowManualDiscard) {
                                $this->line("Skipped {$userId}: manual review reference without local draft");
                                return null;
                            }

                            foreach ($reviews as $review) {

                                // Only unsubmitted pending review drafts.
                                if (
                                    $review->state !== 'pending_review'
                                    || empty($review->updated_at)
                                    || \Carbon\Carbon::parse(
                                        $review->updated_at
                                    )->gte($cutoff)
                                ) {
                                    $this->line("Skipped {$userId}: non-draft or recent manual review");
                                    return null;
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Dry-run result
                            |--------------------------------------------------------------------------
                            */

                            $children = [
                                'registration_manual_application_details' => $applications->count(),
                                'registration_manual_kyc_reviews' => $reviews->count(),
                                'registration_pending_applications' => $receipts->count(),
                                'idk_digilocker_sessions' => $sessions->count(),
                                'ignite_registration_states' => $igniteStates->count(),
                                'distributor_profiles' => $profiles->count(),
                            ];
                            if ($discardVerified) {
                                // Evidence may reference a session; delete it before session rows.
                                $children = [
                                    'idk_kyc_evidence' => $verifiedEvidence->count(),
                                    'idk_kyc_claims' => $verifiedClaims->count(),
                                ] + $children;
                            }
                            $childQueries = [];
                            foreach ($children as $table => $count) {
                                $childQueries[$table] = DB::table($table)->where('user_id', $userId);
                            }
                            foreach ($relatedTables as $table) {
                                $childQueries[$table] = DB::table($table)->where('user_id', $userId);
                                $children[$table] = $childQueries[$table]->lockForUpdate()->get(['user_id'])->count();
                            }

                            // Scope token revocation to this exact User owner.
                            if ($hasTokens) {
                                $childQueries['personal_access_tokens'] = DB::table('personal_access_tokens')
                                    ->useWritePdo()->where('tokenable_id', $userId)
                                    ->whereIn('tokenable_type', $tokenTypes);
                            }
                            if ($hasRefreshTokens) {
                                $childQueries['refresh_tokens'] = DB::table('refresh_tokens')
                                    ->useWritePdo()->where('user_id', $userId);
                            }
                            foreach (['personal_access_tokens', 'refresh_tokens'] as $table) {
                                if (!isset($childQueries[$table])) {
                                    continue;
                                }
                                $tokenQuery = clone $childQueries[$table];
                                $children[$table] = in_array($table, $nonTransactionalTokens, true)
                                    ? $tokenQuery->count()
                                    : $tokenQuery->lockForUpdate()->get(['id'])->count();
                            }

                            foreach ($otherChildReferences as $reference) {
                                $dependent = DB::table($reference->table_name . ' as dependent')
                                    ->join($reference->parent_table . ' as draft_parent',
                                        'dependent.' . $reference->column_name, '=', 'draft_parent.' . $reference->parent_column);
                                if ($reference->parent_table === 'personal_access_tokens') {
                                    $dependent->where('draft_parent.tokenable_id', $userId)
                                        ->whereIn('draft_parent.tokenable_type', $tokenTypes);
                                } else {
                                    $dependent->where('draft_parent.user_id', $userId);
                                }
                                if ($dependent->lockForUpdate()->first(['dependent.' . $reference->column_name])) {
                                    $this->line("Skipped {$userId}: protected child dependency {$reference->table_name}");
                                    return null;
                                }
                            }

                            if ($allowManualDiscard) {
                                $this->warn("User {$userId}: explicit stale manual application discard; receipt, provisioning and ownership guards passed.");
                            }
                            if ($discardVerified) {
                                $this->warn("User {$userId}: local targeted KYC release checks passed. External BA reconciliation and authorization must be confirmed before applying.");
                            }
                            // In targeted verified cleanup, respect actual FK dependencies
                            // between the selected child tables (not just the default order).
                            // No FK constraints or triggers are disabled.
                            $cleanupPhase = 'determine child deletion order';
                            if ($discardVerified) {
                                $transactionalChildren = array_values(array_diff(array_keys($childQueries), $nonTransactionalTokens));
                                $ordered = $this->orderCleanupChildren($transactionalChildren);
                                $childQueries = array_replace(array_fill_keys($ordered, null), $childQueries);
                                $this->line('Transactional child delete order: ' . implode(' -> ', $ordered));
                            }
                            if ($dryRun) {
                                return ['users' => 1] + $children;
                            }

                            $deleted = [];
                            foreach ($childQueries as $table => $childQuery) {
                                if (in_array($table, $nonTransactionalTokens, true)) {
                                    continue;
                                }
                                $cleanupPhase = "delete {$table}";
                                $deleted[$table] = $childQuery->delete();
                                if ($deleted[$table] !== $children[$table]) {
                                    throw new \RuntimeException("Linked records changed in {$table}.");
                                }
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Delete main user record last
                            |--------------------------------------------------------------------------
                            */

                            $cleanupPhase = 'delete users';
                            $deleted['users'] = (clone $query)
                                ->where('users.id', $userId)
                                ->delete();

                            if ($deleted['users'] !== 1) {
                                throw new \RuntimeException(
                                    'User eligibility changed.'
                                );
                            }

                            // The parent DELETE is still uncommitted. Do irreversible
                            // revocation only now, so FK/trigger failures in the core
                            // cleanup cannot unnecessarily revoke credentials.
                            foreach ($nonTransactionalTokens as $table) {
                                $cleanupPhase = "revoke nontransactional {$table}";
                                $tokenQuery = $childQueries[$table];
                                $deleted[$table] = (clone $tokenQuery)->delete();
                                if ($deleted[$table] > 0) {
                                    $this->warn("Revoked {$deleted[$table]} nontransactional tokens in {$table} for user {$userId}; this cannot be rolled back.");
                                }
                                if ((clone $tokenQuery)->exists()) {
                                    throw new \RuntimeException("Token revocation incomplete in {$table}.");
                                }
                            }

                            $cleanupPhase = 'commit transaction';
                            return $deleted;

                        }, 1); // Never retry automatically after irreversible token revocation.

                        if ($result === null) {
                            $stats['skipped']++;

                            continue;
                        }

                        $stats['eligible']++;

                        foreach ($result as $table => $count) {
                            $stats[$table] += $count;
                        }

                        $this->info(
                            ($dryRun ? 'Eligible user: ' : 'Deleted user: ')
                            . $userId
                        );

                    } catch (\Throwable $e) {

                        $stats['failed']++;

                        // Report the source location, without logging query bindings,
                        // credentials or identity data from exception messages.
                        $detail = ' | phase: ' . $cleanupPhase;
                        if ($e instanceof \Illuminate\Database\QueryException) {
                            $errorInfo = $e->errorInfo ?? [];
                            $sqlState = (string) ($errorInfo[0] ?? $e->getCode());
                            $driverCode = (string) ($errorInfo[1] ?? 'unknown');
                            $detail .= ' | SQLSTATE: ' . (preg_match('/^[A-Z0-9]{5}$/D', $sqlState) ? $sqlState : 'unknown');
                            $detail .= ' | driver code: ' . (ctype_digit($driverCode) ? $driverCode : 'unknown');
                            // MySQL FK errors may name the constraint. Routine cron logs
                            // still contain only error codes and constraint identifiers.
                            $driverMessage = (string) ($errorInfo[2] ?? '');
                            // For an explicitly targeted diagnostic only, expose the
                            // custom SIGNAL reason, not Laravel's SQL or bindings.
                            if ($driverCode === '1644' && $sqlState === '45000'
                                && $this->option('user-id') !== null) {
                                $reason = trim(preg_replace('/[\x00-\x1F\x7F]/', ' ', $driverMessage) ?? '');
                                $reason = substr($reason, 0, 512);
                                $this->error('Database reason: ' . \Symfony\Component\Console\Formatter\OutputFormatter::escape(
                                    $reason !== '' ? $reason : '(no driver message available)'
                                ));
                            }
                            if (in_array($driverCode, ['1451', '1452'], true) && preg_match('/CONSTRAINT\s+`([A-Za-z0-9_$-]+)`/i', $driverMessage, $match)) {
                                $detail .= ' | constraint: ' . $match[1];
                            }
                        }
                        if ($e instanceof \ErrorException && preg_match(
                            '/^(Undefined property: (?:stdClass::)?\$[a-zA-Z_][a-zA-Z0-9_]*|Undefined variable \$[a-zA-Z_][a-zA-Z0-9_]*)$/D',
                            $e->getMessage()
                        )) {
                            $detail .= ' | ' . $e->getMessage();
                        }
                        $this->error(
                            'Cleanup failed for user ID: '
                            . $userId
                            . ' | '
                            . get_class($e)
                            . ' | ' . basename($e->getFile()) . ':' . $e->getLine()
                            . $detail
                        );

                    } finally {
                        try {
                            if ($locked) {
                                DB::connection()->selectOne(
                                    'SELECT RELEASE_LOCK(?) AS released', [$lockKey], false
                                );
                            }
                        } finally {
                            if ($accountLocked && $accountLock) {
                                $accountLock->release();
                            }
                        }
                    }
                }
            }, 'users.id', 'id');

        /*
        |--------------------------------------------------------------------------
        | Final cleanup summary
        |--------------------------------------------------------------------------
        */

        $this->info('========================================');

        $summary = [
            ['Eligible users', $stats['eligible']],
            ['Skipped users', $stats['skipped']],
            ['Failed users', $stats['failed']],
        ];
        foreach ($cleanupTables as $table) {
            $summary[] = [$table, $stats[$table]];
        }
        $this->table(['Table / Status', $dryRun ? 'Eligible' : 'Count'], $summary);

        if ($dryRun) {
            $this->warn('DRY RUN: No records deleted.');
        }

        $this->info('Cleanup completed at: ' . now());
        $this->info('========================================');

        return ($stats['failed'] > 0 || ($targetId !== null && ($stats['skipped'] > 0 || $stats['eligible'] !== 1)))
            ? self::FAILURE
            : self::SUCCESS;
    }

    /** Return child-before-parent order for the selected transactional tables. */
    private function orderCleanupChildren(array $tables): array
    {
        if (count($tables) < 2) {
            return $tables;
        }
        $edges = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->useWritePdo()
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereRaw('REFERENCED_TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', $tables)
            ->whereIn('REFERENCED_TABLE_NAME', $tables)
            ->selectRaw('TABLE_NAME AS child_table, REFERENCED_TABLE_NAME AS parent_table')
            ->distinct()->get();
        $parents = array_fill_keys($tables, []);
        $incoming = array_fill_keys($tables, 0);
        foreach ($edges as $edge) {
            $child = $edge->child_table;
            $parent = $edge->parent_table;
            if ($child === $parent || in_array($parent, $parents[$child], true)) {
                continue;
            }
            $parents[$child][] = $parent;
            $incoming[$parent]++;
        }
        $ordered = [];
        while (count($ordered) < count($tables)) {
            $next = null;
            foreach ($tables as $table) {
                if ($incoming[$table] === 0 && !in_array($table, $ordered, true)) {
                    $next = $table;
                    break;
                }
            }
            if ($next === null) {
                $this->warn('Cyclic foreign-key dependency between cleanup tables; no deletion attempted.');
                throw new \RuntimeException('Cyclic cleanup dependency.');
            }
            $ordered[] = $next;
            foreach ($parents[$next] as $parent) {
                $incoming[$parent]--;
            }
        }
        return $ordered;
    }

    private function isStale(object $row, $cutoff): bool
    {
        $lastActivity = $row->updated_at ?? $row->created_at ?? null;
        return !empty($lastActivity) && \Carbon\Carbon::parse($lastActivity)->lt($cutoff);
    }
}
