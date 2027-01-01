<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks the shifts closed with card, transfer and other sales saved net of returns. Existing shifts keep the gross
     * figures they were closed with, and stay unmarked.
     */
    public function up(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->boolean('totals_are_net')->default(false)->after('total_sales_other');
        });
    }
};
