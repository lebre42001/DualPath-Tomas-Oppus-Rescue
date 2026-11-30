<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lora_node_states', function (Blueprint $table): void {
            $table->string('recovery_protocol', 24)->nullable();
            $table->string('recovery_state', 24)->nullable();
            $table->string('reset_reason', 24)->nullable();
            $table->unsignedInteger('recovery_count')->nullable();
            $table->unsignedInteger('radio_recovery_count')->nullable();
            $table->timestamp('recovery_reported_at')->nullable();
            $table->timestamp('recovery_observed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lora_node_states', function (Blueprint $table): void {
            $table->dropColumn(['recovery_protocol', 'recovery_state', 'reset_reason', 'recovery_count',
                'radio_recovery_count', 'recovery_reported_at', 'recovery_observed_at']);
        });
    }
};
