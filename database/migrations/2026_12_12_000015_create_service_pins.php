<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_pins', function (Blueprint $table) {
            $table->foreignId('membership_id')->primary()->constrained('team_members')->cascadeOnDelete();
            $table->string('verifier');
            $table->string('key_id', 64);
            $table->uuid('version');
            $table->boolean('invalidated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_pins');
    }
};
