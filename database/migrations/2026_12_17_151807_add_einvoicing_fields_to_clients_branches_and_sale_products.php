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
        // All nullable and unused until a tenant gets the "einvoicing" module:
        // existing rows keep working exactly as before.
        Schema::table('clients', function (Blueprint $table) {
            $table->string('identification_type', 4)->nullable()->after('document');
            $table->string('legal_organization', 2)->nullable()->after('identification_type');
            $table->string('tribute_code', 4)->nullable()->after('legal_organization');
            $table->string('municipality_code', 8)->nullable()->after('tribute_code');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->unsignedInteger('einvoice_numbering_range_id')->nullable();
        });

        // The tax rate at the moment of the sale: products.tax can change later.
        Schema::table('sale_products', function (Blueprint $table) {
            $table->decimal('tax_rate', 5, 2)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_products', function (Blueprint $table) {
            $table->dropColumn('tax_rate');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('einvoice_numbering_range_id');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['identification_type', 'legal_organization', 'tribute_code', 'municipality_code']);
        });
    }
};
