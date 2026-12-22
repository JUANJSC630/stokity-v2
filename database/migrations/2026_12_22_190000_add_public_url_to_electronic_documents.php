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
        // The page of Factus where anyone with the link sees the validated document without logging in: what the
        // business shares by WhatsApp. Nullable: documents validated before this column keep working without it.
        Schema::table('electronic_documents', function (Blueprint $table) {
            $table->text('public_url')->nullable()->after('qr_url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('electronic_documents', function (Blueprint $table) {
            $table->dropColumn('public_url');
        });
    }
};
