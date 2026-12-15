<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('registration_manual_verified_attestations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('recorded_by');
            $table->string('issuer', 128);
            $table->string('evidence_id', 128);
            $table->char('application_ref', 64)->index();
            $table->char('payload_digest', 64);
            $table->char('signing_key_digest', 64);
            $table->longText('encrypted_payload');
            $table->string('signature', 128);
    $table->timestamp('evidence_expires_at')
    ->index('manual_attestation_expiry_idx');
            $table->timestamps();
            $table->unique(['issuer', 'evidence_id'], 'manual_attestation_issuer_evidence_unique');
        });
    }
    public function down(): void
    {
        throw new \RuntimeException('Preserve review audit evidence under an approved retention process.');
    }
};
