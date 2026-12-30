<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('branch_id')->constrained();
            $table->foreignId('requested_by')->constrained('team_members');
            $table->string('device_hash', 64);
            // Consuming the request releases its slot in the same write as the audit link.
            $table->string('pending_session', 64)->nullable()->unique();
            $table->timestamp('expires_at', 6)->index();
            $table->foreignId('bill_id')->constrained();
            $table->foreignId('dining_table_id')->constrained();
            $table->integer('previous_count');
            $table->integer('new_count');
            $table->string('revision', 64);
            $table->foreignId('approved_by')->nullable()->constrained('team_members');
            $table->timestamp('approved_at', 6)->nullable();
            $table->foreignId('guest_count_change_id')->nullable()->unique()->constrained();
            $table->index(['branch_id', 'device_hash', 'approved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_approvals');
    }
};
