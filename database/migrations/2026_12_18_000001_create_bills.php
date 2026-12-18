<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_table_id')->constrained();
            $table->foreignId('opened_by')->constrained('team_members');
            $table->foreignId('waiter_id')->constrained('team_members');
            $table->integer('guest_count');
            $table->timestamp('opened_at', 6);
            $table->timestamp('visit_ended_at', 6)->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX bills_active_visit ON bills (dining_table_id) WHERE visit_ended_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('bills');
    }
};
