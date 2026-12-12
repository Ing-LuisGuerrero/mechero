<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_deactivations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('membership_id');
            $table->foreign(['restaurant_id', 'membership_id'])->references(['team_id', 'id'])->on('team_members');
            $table->uuid('attempt')->unique();
            $table->string('revision', 64);
            $table->text('reason')->nullable();
            $table->timestamp('created_at', 6);
            $table->timestamp('deliver_at', 6)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_deactivations');
    }
};
