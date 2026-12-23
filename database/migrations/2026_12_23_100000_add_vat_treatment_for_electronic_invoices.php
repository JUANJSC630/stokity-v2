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
        // A product at 0 % of IVA is either exempt or excluded, and the invoice must say which. The business chooses
        // once how its 0 % products are treated (excluded unless it says otherwise: most of what a shop sells at 0 %
        // is excluded), a product can differ, and the sale keeps what applied when it was made.
        Schema::table('einvoicing_accounts', function (Blueprint $table) {
            $table->string('zero_rate_vat', 10)->default('excluded')->after('is_vat_responsible');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('vat_treatment', 10)->nullable()->after('tax');
        });

        Schema::table('sale_products', function (Blueprint $table) {
            $table->string('vat_treatment', 10)->nullable()->after('tax_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_products', function (Blueprint $table) {
            $table->dropColumn('vat_treatment');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('vat_treatment');
        });

        Schema::table('einvoicing_accounts', function (Blueprint $table) {
            $table->dropColumn('zero_rate_vat');
        });
    }
};
