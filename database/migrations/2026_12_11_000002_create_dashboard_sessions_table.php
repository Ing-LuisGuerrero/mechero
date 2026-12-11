<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('credential_hash', 64)->unique();
            $table->unsignedBigInteger('security_version');
            $table->timestampTz('authenticated_at', 6);
            $table->timestampTz('idle_expires_at', 6);
            $table->timestampTz('absolute_expires_at', 6);
            $table->timestampTz('ended_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_sessions');
    }
};
