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
        // Both nullable: a product without a promotion, and every sale already made, keep working as before.
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('discount_percent', 5, 2)->nullable();
            $table->date('discount_ends_on')->nullable();
        });

        // The list price at the moment of the sale, only to show "before / now": sale_products.price stays what was charged.
        Schema::table('sale_products', function (Blueprint $table) {
            $table->decimal('list_price', 10, 2)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_products', function (Blueprint $table) {
            $table->dropColumn('list_price');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['discount_percent', 'discount_ends_on']);
        });
    }
};
