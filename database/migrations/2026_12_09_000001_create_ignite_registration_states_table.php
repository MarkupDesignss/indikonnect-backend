<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ignite_registration_states', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('approved_ba_id', 50)->nullable()->unique();
            $table->char('approved_identity_hash', 64)->nullable();
            $table->string('attempt_ref', 100)->nullable()->unique();
            $table->longText('attempt_payload')->nullable(); // Laravel-encrypted JSON
            $table->char('attempt_identity_hash', 64)->nullable();
            $table->string('attempt_status', 20)->default('none');
            $table->string('issued_ba_id', 50)->nullable()->unique();
            $table->timestamps();
        });
        // Do not blindly retry old timestamp-based registrations with a new reference.
        // Existing step-6+ drafts without a local BA need evidence that no remote member exists.
        DB::table('users')->where('account_type', 'distributor')->where('is_registered', 0)
            ->where('registration_step', '>=', 6)
            ->where(function ($q) { $q->whereNull('distributor_id')->orWhere('distributor_id', ''); })
            ->select('id')->orderBy('id')->chunkById(500, function ($users) {
                $now = now();
                DB::table('ignite_registration_states')->insertOrIgnore($users->map(fn ($user) => [
                    'user_id' => $user->id, 'attempt_status' => 'legacy_review', 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        // Destructive rollback loses idempotency evidence. Export/reconcile first.
        throw new \RuntimeException('Do not drop Ignite registration state without reconciling all remote registration attempts.');
    }
};
