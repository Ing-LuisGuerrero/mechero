<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminal_pairings', function (Blueprint $table) {
            $table->string('browser_hash', 64)->primary();
            $table->string('code', 12)->unique();
            $table->string('identifier', 6);
            $table->timestamp('expires_at', 6)->index();
            $table->foreignId('approved_by')->nullable()->constrained('users')->cascadeOnDelete();
            $table->char('approval_browser_hash', 64)->nullable()->index();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('revision', 64)->nullable();
            $table->timestamp('confirmed_until', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_pairings');
    }
};
