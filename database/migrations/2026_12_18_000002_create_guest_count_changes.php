<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_count_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->index()->constrained();
            $table->foreignId('changed_by')->constrained('team_members');
            $table->timestamp('changed_at', 6);
            $table->integer('previous_count');
            $table->integer('new_count');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_count_changes');
    }
};
