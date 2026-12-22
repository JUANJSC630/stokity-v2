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
        // The NIT that issued the document, as Factus reported it when the DIAN validated it: the ticket prints this
        // one, not whatever the business settings say today. Nullable: nothing has been validated yet anywhere.
        Schema::table('electronic_documents', function (Blueprint $table) {
            $table->string('issuer_nit', 24)->nullable()->after('qr_url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('electronic_documents', function (Blueprint $table) {
            $table->dropColumn('issuer_nit');
        });
    }
};
