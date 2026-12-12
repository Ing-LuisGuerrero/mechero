<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_pin_retries', function (Blueprint $table) {
            $table->foreignId('membership_id')->primary()->constrained('team_members');
            $table->unsignedSmallInteger('failures');
            $table->timestamp('paused_until', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_pin_retries');
    }
};
