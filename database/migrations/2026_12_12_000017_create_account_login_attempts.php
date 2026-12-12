<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_login_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('passkey_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('security_fingerprint', 64);
            $table->timestamp('expires_at', 6)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_login_attempts');
    }
};
