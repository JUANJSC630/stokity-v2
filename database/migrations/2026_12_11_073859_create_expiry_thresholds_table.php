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
        // Expiry traffic-light rules of the optional "batches" module
        // (option "expiry_alerts"), set by the super admin only. A row with
        // supplier_id NULL is the business rule; one per supplier overrides
        // it and can add how long before expiry the supplier still takes
        // returns. No row at all = the system default (60 / 120 days).
        Schema::create('expiry_thresholds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('red_days')->nullable();
            $table->unsignedSmallInteger('yellow_days')->nullable();
            $table->unsignedSmallInteger('return_days')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'supplier_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('expiry_thresholds');
    }
};
