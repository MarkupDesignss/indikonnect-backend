<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Empty storage for independently verified enrollment only. No backfill.
        Schema::create('idk_manual_verified_evidence', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('issuer', 128);
            $table->string('evidence_id', 128);
            $table->char('application_ref', 64);
            $table->char('payload_hash', 64);
            $table->char('pan_fingerprint', 64);
            $table->char('bank_fingerprint', 64);
            $table->char('personal_fingerprint', 64);
            $table->char('aadhaar_last4', 4);
            $table->char('location_fingerprint', 64);
            $table->timestamp('documents_verified_at');
            $table->timestamp('bank_verified_at');
            $table->timestamp('approved_at');
            $table->unsignedBigInteger('approved_by');
            $table->timestamps();
            $table->unique(['issuer', 'evidence_id'], 'idk_manual_evidence_issuer_id_unique');
        });
    }

    public function down(): void
    {
        // Evidence must be retained under the approved retention policy.
        throw new RuntimeException('Manual identity evidence cannot be dropped by rollback.');
    }
};
