<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_service_login_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('passkey_id')->nullable();
            $table->char('credential_hash', 64)->unique();
            $table->char('security_fingerprint', 64);
            $table->timestampTz('primary_verified_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('completed_at', 6)->nullable();
        });
        Schema::create('personal_service_passkey_challenges', function (Blueprint $table) {
            $table->id();
            $table->char('credential_hash', 64)->unique();
            $table->json('options');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('completed_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_service_passkey_challenges');
        Schema::dropIfExists('personal_service_login_attempts');
    }
};
