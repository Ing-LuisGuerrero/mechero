<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('name');
            $table->timestamp('authorized_at', 6);
            $table->timestamp('revoked_at', 6)->nullable();
            $table->string('credential_hash', 64)->nullable()->unique();
            $table->index(['branch_id', 'authorized_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_terminals');
    }
};
