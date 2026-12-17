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
        // Optional catalog modules (App\Enums\FeatureModule) switched on per
        // tenant by the super admin only. NULL means every module is off —
        // existing tenants need no backfill.
        Schema::table('tenants', function (Blueprint $table) {
            $table->json('features')->nullable()->after('web_store_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('features');
        });
    }
};
