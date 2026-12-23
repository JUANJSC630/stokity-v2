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
        // Who the invoice was issued to, as it was asked for at the counter (type, number, name and e-mail). It does
        // not have to be the client of the sale, and the credit notes and the retries of the invoice use the same one.
        Schema::table('electronic_documents', function (Blueprint $table) {
            $table->json('customer')->nullable()->after('qr_url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('electronic_documents', function (Blueprint $table) {
            $table->dropColumn('customer');
        });
    }
};
