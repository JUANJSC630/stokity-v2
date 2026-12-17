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
        // Platform-wide audit trail of the super admin's module switches —
        // like tenant_impersonations, not tenant business data, so it has no
        // BelongsToTenant scope. Append-only.
        Schema::create('tenant_feature_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignId('super_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('feature', 64);
            $table->boolean('enabled');
            $table->string('profile', 32)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_feature_changes');
    }
};
