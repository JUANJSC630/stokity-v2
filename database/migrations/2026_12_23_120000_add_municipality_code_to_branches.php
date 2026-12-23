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
        // The municipality (DANE code) of a branch: with its address, phone and e-mail it is the establishment that
        // issues the electronic invoice. Without it the invoice goes out with the address registered for the NIT.
        Schema::table('branches', function (Blueprint $table) {
            $table->string('municipality_code', 5)->nullable()->after('address');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('municipality_code');
        });
    }
};
