<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('registration_manual_application_details', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('user_id')->primary();
            $table->text('bank_payload');
            $table->char('bank_fingerprint',64)->index();
            $table->timestamp('bank_duplicate_checked_at');
            $table->text('location_payload')->nullable();
            $table->timestamp('location_saved_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void { throw new \RuntimeException('Preserve sensitive application records under approved retention before removal.'); }
};
