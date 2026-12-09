<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ignite_registration_legacy_identities', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('ba_id', 50)->unique();
            $table->char('email_hash', 64)->unique();
            $table->char('name_hash', 64);
            $table->char('phone_hash', 64)->nullable();
            $table->char('source_sha256', 64);
            $table->timestamps();
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Preserve historical identity evidence; review any rollback with the DBA.');
    }
};
