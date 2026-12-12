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
        // Why a lot was written off and where the units went (optional
        // "batches" module, option "write_off"). Null for every other entry.
        Schema::table('batch_movements', function (Blueprint $table) {
            $table->string('reason', 24)->nullable()->after('quantity');
            $table->string('destination', 24)->nullable()->after('reason');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('batch_movements', function (Blueprint $table) {
            $table->dropColumn(['reason', 'destination']);
        });
    }
};
