<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('registration_manual_document_decisions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->char('application_ref', 64);
            $table->string('document', 16);
            $table->string('decision', 16);
            $table->unsignedBigInteger('reviewed_by');
            $table->string('reason_code', 40)->nullable();
            $table->timestamp('reviewed_at');
            $table->unique(['user_id','application_ref','document'], 'manual_doc_decision_unique');
        });
    }
    public function down(): void {
        Schema::dropIfExists('registration_manual_document_decisions');
    }
};
