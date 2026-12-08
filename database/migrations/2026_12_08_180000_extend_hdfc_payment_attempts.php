<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('hdfc_payment_attempts', function(Blueprint $t) {
            $t->decimal('received_amount',14,2)->nullable();
            $t->string('received_currency',3)->nullable();
            $t->string('review_reason',255)->nullable();
            $t->timestamp('last_checked_at')->nullable();
            $t->index(['status','last_checked_at'],'hdfc_reconcile_idx');
            $t->index(['gateway','transaction_id'],'hdfc_txn_idx');
        });
        Schema::create('hdfc_checkout_requests',function(Blueprint $t){
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('request_key',100); $t->string('request_hash',64); $t->unsignedBigInteger('order_id'); $t->timestamps(); $t->unique(['user_id','request_key']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('hdfc_checkout_requests');
        Schema::table('hdfc_payment_attempts', function(Blueprint $t){$t->dropIndex('hdfc_reconcile_idx');$t->dropIndex('hdfc_txn_idx');$t->dropColumn(['received_amount','received_currency','review_reason','last_checked_at']);});
    }
};
