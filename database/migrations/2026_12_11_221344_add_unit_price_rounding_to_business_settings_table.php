<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Optional "presentations" module: the multiple the unit price derived
        // from a box price is rounded up to (null = no rounding). Set by the
        // super admin only, never through the business settings form.
        Schema::table('business_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('unit_price_rounding')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $table->dropColumn('unit_price_rounding');
        });
    }
};
