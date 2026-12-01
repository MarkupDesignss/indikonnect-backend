<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('retail_combo_discount', 12, 2)
                ->default(0.00)
                ->after('retail_discount_value');

            $table->decimal('distributor_combo_discount', 12, 2)
                ->default(0.00)
                ->after('distributor_discount_value');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'retail_combo_discount',
                'distributor_combo_discount',
            ]);
        });
    }
};