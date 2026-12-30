<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminal_approval_sessions', function (Blueprint $table) {
            $table->char('session_hash', 64)->primary();
            $table->boolean('signed_out')->default(false);
            $table->timestamp('expires_at', 6)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_approval_sessions');
    }
};
