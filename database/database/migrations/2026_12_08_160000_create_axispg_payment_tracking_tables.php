<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('axispg_payment_checks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('order_id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('request_key', 100)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->unique(['user_id', 'request_key'], 'axispg_checkout_request_unique');
            $table->boolean('auto_fulfill')->default(false);
            $table->string('state', 32)->default('pending');
            $table->string('status_code', 32)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->index(['auto_fulfill', 'state', 'last_checked_at'], 'axispg_checks_poll_index');
        });
        Schema::create('axispg_payment_attempts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('gateway_transaction_id', 191)->unique();
            $table->string('gateway_status', 32);
            $table->string('status_code', 32);
            $table->unsignedBigInteger('amount_paise');
            $table->string('currency', 3);
            $table->string('resolution', 32);
            $table->string('review_reason', 255)->nullable();
            $table->boolean('invoice_pending')->default(false);
            $table->timestamps();
            $table->index(['resolution', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('axispg_payment_attempts');
        Schema::dropIfExists('axispg_payment_checks');
    }
};
