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
        // An invoice or credit note sent to the DIAN through Factus for a sale.
        // reference_code is what makes a resend safe: Factus answers with the
        // same document instead of issuing a second one.
        Schema::create('electronic_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('sale_return_id')->nullable()->constrained();
            $table->foreignId('parent_id')->nullable()->constrained('electronic_documents');
            $table->string('kind', 16);
            $table->string('reference_code', 64)->unique();
            $table->string('status', 16);
            $table->string('environment', 16);
            $table->unsignedInteger('numbering_range_id')->nullable();
            $table->string('number', 32)->nullable();
            $table->string('document_key', 128)->nullable();
            $table->text('qr_url')->nullable();
            $table->decimal('total', 12, 2);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'sale_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('electronic_documents');
    }
};
