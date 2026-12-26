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
        // Who wrote a quote: once charged, its seller_id is whoever charged it.
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('quoted_by_user_id')->nullable()->after('seller_id')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quoted_by_user_id');
        });
    }
};
