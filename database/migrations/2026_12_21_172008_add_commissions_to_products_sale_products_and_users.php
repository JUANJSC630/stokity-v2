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
        // All of it unused until a tenant gets the "commissions" module: existing rows keep working as before.
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('commission_percent', 5, 2)->nullable();
        });

        // What the line earned its seller at the moment of the sale: changing the product's percentage later never touches it.
        Schema::table('sale_products', function (Blueprint $table) {
            $table->decimal('commission_percent', 5, 2)->nullable();
            $table->decimal('commission_amount', 12, 2)->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('earns_commission')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('earns_commission');
        });

        Schema::table('sale_products', function (Blueprint $table) {
            $table->dropColumn(['commission_percent', 'commission_amount']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('commission_percent');
        });
    }
};
