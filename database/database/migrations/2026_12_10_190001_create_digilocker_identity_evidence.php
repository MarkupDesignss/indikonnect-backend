<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        foreach (['users','distributor_profiles'] as $table) {
            $row = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            if (strtolower((string)($row->engine ?? '')) !== 'innodb') {
                throw new RuntimeException('Convert '.$table.' to InnoDB in a reviewed maintenance migration first.');
            }
        }
        if (DB::table('distributor_profiles')->select('user_id')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate distributor profiles require reconciliation first.');
        }
        Schema::table('distributor_profiles', function(Blueprint $t){$t->unique('user_id','idk_unique_distributor_profile_owner');});
        // No deletion cascade: retain identity claims for incident investigation and ownership review.
        Schema::create('idk_digilocker_sessions', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('provider_session_id', 64)->unique();
            $t->char('binding', 64);
            $t->text('authorization_url_encrypted');
            $t->string('state', 20)->default('created');
            $t->timestamp('consented_at');
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        Schema::create('idk_kyc_claims', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->string('kind', 24);
            $t->char('fingerprint', 64);
            $t->unique(['kind','fingerprint'], 'idk_kyc_unique_identity');
            $t->unique(['user_id','kind'], 'idk_kyc_one_identity_per_owner');
            $t->timestamps();
        });
        Schema::create('idk_kyc_evidence', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->unsignedBigInteger('user_id')->primary();
            $t->uuid('session_id')->unique();
            $t->char('subject_fingerprint',64);
            $t->char('pan_fingerprint',64);
            $t->char('personal_fingerprint',64);
            $t->char('aadhaar_last4',4);
            $t->string('pan_transaction_id',100)->unique();
            $t->timestamp('documents_verified_at');
            $t->char('bank_fingerprint',64)->nullable();
            $t->string('bank_transaction_id',100)->nullable()->unique();
            $t->timestamp('bank_verified_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void {
        throw new RuntimeException('Automatic rollback would destroy identity ownership evidence. Restore only through a reviewed recovery plan.');
    }
};
