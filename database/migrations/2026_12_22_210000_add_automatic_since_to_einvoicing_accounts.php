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
        // When the business was switched to "invoice every sale by itself". Only sales made from then on are invoiced
        // by the scheduled task: turning it on never reaches back to the sales already made.
        Schema::table('einvoicing_accounts', function (Blueprint $table) {
            $table->timestamp('automatic_since')->nullable()->after('mode');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('einvoicing_accounts', function (Blueprint $table) {
            $table->dropColumn('automatic_since');
        });
    }
};
