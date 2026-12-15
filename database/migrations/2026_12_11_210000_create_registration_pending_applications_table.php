<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('registration_pending_applications', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('user_id')->primary();
            $table->timestamp('submitted_at');
            $table->string('acknowledgement_version', 64);
        });
    }
    public function down(): void {
        throw new \RuntimeException('Preserve submitted application receipts before removal.');
    }
};
