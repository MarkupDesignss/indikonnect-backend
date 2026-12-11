<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('razorpay_checkout_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('request_key', 100);
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('order_id');
            $table->longText('response_json');
            $table->unique(['user_id', 'request_key']);
            $table->timestamps();
        });
        Schema::create('razorpay_payment_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('gateway_order_id', 100)->unique();
            $table->unsignedBigInteger('amount_paise');
            $table->string('currency', 3);
            $table->string('gateway_status', 32)->default('created');
            $table->timestamp('last_checked_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('razorpay_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('gateway_order_id', 100)->index();
            $table->string('gateway_payment_id', 100)->unique();
            $table->unsignedBigInteger('amount_paise');
            $table->unsignedBigInteger('refunded_paise')->default(0);
            $table->string('currency', 3);
            $table->string('gateway_status', 32);
            $table->string('method', 32)->nullable();
            $table->string('resolution', 40)->default('pending')->index();
            $table->string('error_code', 100)->nullable();
            $table->text('review_reason')->nullable();
            $table->boolean('invoice_pending')->default(false)->index();
            $table->timestamp('invoice_last_attempt_at')->nullable();
            $table->timestamps();
        });
        Schema::create('razorpay_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 191)->unique();
            $table->string('event_type', 80);
            $table->string('gateway_order_id', 100)->nullable();
            $table->string('gateway_payment_id', 100)->nullable();
            $table->string('refund_id', 100)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable()->index();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('razorpay_webhook_events');
        Schema::dropIfExists('razorpay_payment_attempts');
        Schema::dropIfExists('razorpay_payment_sessions');
        Schema::dropIfExists('razorpay_checkout_requests');
    }
};
