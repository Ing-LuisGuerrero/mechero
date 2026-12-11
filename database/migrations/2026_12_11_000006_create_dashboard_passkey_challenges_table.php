<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_passkey_challenges', function (Blueprint $table) {
            $table->id();
            $table->char('credential_hash', 64)->unique();
            $table->json('options');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('completed_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_passkey_challenges');
    }
};
