<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_pin_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_id')->constrained('team_members')->cascadeOnDelete();
            $table->string('event');
            $table->string('revision', 64)->unique();
            $table->timestamp('created_at', 6);
            $table->timestamp('deliver_at', 6)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_pin_notices');
    }
};
