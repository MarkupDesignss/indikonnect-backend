<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Speeds up the duplicate checks. Plain (non-unique) indexes: legacy data may already repeat. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('distributor_profiles', function (Blueprint $t) {
            $t->index('aadhaar_hash', 'dp_aadhaar_hash_idx');
            $t->index('pan_hash', 'dp_pan_hash_idx');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->index('phone', 'users_phone_idx');
            $t->index('email', 'users_email_idx');
            $t->index('distributor_id', 'users_distributor_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('distributor_profiles', function (Blueprint $t) {
            $t->dropIndex('dp_aadhaar_hash_idx');
            $t->dropIndex('dp_pan_hash_idx');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropIndex('users_phone_idx');
            $t->dropIndex('users_email_idx');
            $t->dropIndex('users_distributor_id_idx');
        });
    }
};
