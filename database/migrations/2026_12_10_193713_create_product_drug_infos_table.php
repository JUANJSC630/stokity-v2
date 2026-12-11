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
        // Optional "drug_info" module (App\Enums\FeatureModule::DrugInfo).
        // A separate 1:1 table instead of columns on products, so the product
        // payload every screen, PDF and the storefront API receive stays
        // exactly the same for tenants that never enable the module.
        Schema::create('product_drug_infos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('active_ingredients', 500)->nullable();
            $table->string('concentration', 100)->nullable();
            $table->string('dosage_form', 100)->nullable();
            $table->string('laboratory', 150)->nullable();
            $table->string('sanitary_registration', 50)->nullable();
            $table->timestamps();

            $table->index('tenant_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_drug_infos');
    }
};
