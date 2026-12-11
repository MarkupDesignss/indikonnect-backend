<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('registration_manual_kyc_reviews', function (Blueprint $table) {
            // Nullable on existing rows: never fabricate historical checks.
            $table->string('check_method', 32)->nullable();
            $table->timestamp('aadhaar_duplicate_checked_at')->nullable();
            $table->timestamp('pan_duplicate_checked_at')->nullable();
            $table->string('check_scope', 64)->nullable();
        });
    }
    public function down(): void {
        throw new \RuntimeException('Preserve check audit metadata before removal.');
    }
};
