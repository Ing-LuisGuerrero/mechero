<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminal_employee_sessions', function (Blueprint $table) {
            $table->foreignId('terminal_id')->primary()->constrained('service_terminals')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('team_members')->cascadeOnDelete();
            $table->string('binding', 64);
            $table->timestamp('idle_expires_at', 6)->index();
            $table->timestamp('absolute_expires_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_employee_sessions');
    }
};
