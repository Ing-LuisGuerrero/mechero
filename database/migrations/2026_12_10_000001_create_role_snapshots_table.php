<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained('teams')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('template');
            $table->json('grants');
            $table->uuid('creation_attempt');
            $table->string('reviewed_revision', 64);
            $table->timestamps();
            $table->unique(['restaurant_id', 'creation_attempt']);
            $table->unique(['restaurant_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_snapshots');
    }
};
