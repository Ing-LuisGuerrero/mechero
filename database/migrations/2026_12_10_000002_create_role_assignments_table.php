<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('membership_id');
            $table->foreignId('role_snapshot_id');
            $table->unique(['membership_id', 'role_snapshot_id']);
            $table->foreign(['restaurant_id', 'membership_id'])->references(['team_id', 'id'])->on('team_members')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'role_snapshot_id'])->references(['restaurant_id', 'id'])->on('role_snapshots')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_assignments');
    }
};
