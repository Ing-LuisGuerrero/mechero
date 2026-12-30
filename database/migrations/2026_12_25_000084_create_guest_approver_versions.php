<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_approver_versions', function (Blueprint $table) {
            $table->foreignId('membership_id')->constrained('team_members');
            $table->foreignId('branch_id')->constrained('branches');
            $table->uuid('version');
            $table->primary(['branch_id', 'membership_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_approver_versions');
    }
};
