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
        // Optional "einvoicing" module (App\Enums\FeatureModule::ElectronicInvoicing).
        // One Factus account per tenant: Factus issues API credentials per NIT.
        // The credentials are encrypted by the model and only the super admin sets them.
        Schema::create('einvoicing_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('environment', 16)->default('sandbox');
            $table->text('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->text('username')->nullable();
            $table->text('password')->nullable();
            $table->string('mode', 16)->default('on_request');
            $table->boolean('is_vat_responsible')->default(true);
            $table->unsignedInteger('credit_note_range_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('einvoicing_accounts');
    }
};
