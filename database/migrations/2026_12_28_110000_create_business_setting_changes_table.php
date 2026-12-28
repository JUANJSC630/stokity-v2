<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_setting_changes')) {
            return;
        }

        Schema::create('business_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('field', 60);
            $table->string('old_value', 190)->nullable();
            $table->string('new_value', 190)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'field', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_setting_changes');
    }
};
