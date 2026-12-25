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
        // Register of the optional "controlled_drugs" module: one row per controlled line that was sold. What it says is
        // copied, not looked up, and its links go to null instead of taking the row with them: an entry never disappears.
        Schema::create('controlled_dispensings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_product_id')->nullable()->constrained('sale_products')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sale_code');
            $table->string('product_name');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('returned_quantity')->default(0);
            $table->json('lots')->nullable();
            $table->string('patient_name');
            $table->string('patient_document', 50);
            $table->string('prescription_number', 50);
            $table->string('prescriber_name', 120)->nullable();
            $table->timestamp('dispensed_at');
            $table->timestamp('annulled_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'dispensed_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('controlled_dispensings');
    }
};
