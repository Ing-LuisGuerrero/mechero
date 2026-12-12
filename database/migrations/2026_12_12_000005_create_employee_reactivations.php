<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_reactivations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('membership_id');
            $table->foreign(['restaurant_id', 'membership_id'])->references(['team_id', 'id'])->on('team_members');
            $table->foreignId('owner_id')->constrained('users');
            $table->foreignId('employee_id')->constrained('users');
            $table->json('previous_roles');
            $table->json('role_ids');
            $table->unsignedInteger('revision')->default(1);
            $table->string('status')->default('pending');
            $table->timestamp('expires_at', 6);
            $table->timestamps(6);
        });
        DB::statement("CREATE UNIQUE INDEX pending_reactivation ON employee_reactivations (membership_id) WHERE status = 'pending'");
        Schema::create('reactivation_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reactivation_id')->constrained('employee_reactivations');
            $table->uuid('attempt')->unique();
            $table->string('event');
            $table->timestamp('created_at', 6);
            $table->timestamp('deliver_at', 6)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reactivation_notices');
        Schema::dropIfExists('employee_reactivations');
    }
};
