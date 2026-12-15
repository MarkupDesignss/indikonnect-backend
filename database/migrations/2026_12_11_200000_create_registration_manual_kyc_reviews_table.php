<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('registration_manual_kyc_reviews', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('state', 32)->default('pending_review');
            $table->char('aadhaar_last4', 4);
            $table->text('encrypted_pan');
            $table->longText('masked_aadhaar_photo');
            $table->longText('pan_photo');
            $table->longText('applicant_photo')->nullable();
            $table->timestamp('consented_at');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }
    public function down(): void {
        // Intentionally fail closed: dropping this table destroys sensitive review records.
        throw new \RuntimeException('Export or dispose of review records under an approved retention process before removing this table.');
    }
};
