<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained('teams');
            $table->string('email');
            $table->foreignId('inviter_id')->constrained('users');
            $table->foreignId('authorizer_id')->constrained('users');
            $table->boolean('authorized_as_owner');
            $table->foreignId('role_snapshot_id');
            $table->foreign(['restaurant_id', 'role_snapshot_id'])->references(['restaurant_id', 'id'])->on('role_snapshots');
            $table->unsignedInteger('revision')->default(1);
            $table->string('status')->default('pending');
            $table->timestamp('expires_at', 6);
            $table->foreignId('respondent_id')->nullable()->constrained('users');
            $table->timestamps(6);
        });
        DB::statement("CREATE UNIQUE INDEX pending_employee_invitation ON employee_invitations (restaurant_id, email) WHERE status = 'pending'");

        Schema::create('employee_invitation_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->constrained('employee_invitations');
            $table->uuid('attempt')->unique();
            $table->string('event');
            $table->foreignId('actor_id')->constrained('users');
            $table->foreignId('recipient_id')->nullable()->constrained('users');
            $table->unsignedInteger('revision');
            $table->foreignId('role_snapshot_id')->constrained('role_snapshots');
            $table->timestamp('created_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_invitation_notices');
        Schema::dropIfExists('employee_invitations');
    }
};
