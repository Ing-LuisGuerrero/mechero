<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preparation_requests', function (Blueprint $table) {
            $table->foreignId('line_id')->primary()->constrained('order_lines');
            $table->foreignId('branch_id')->constrained();
            // A request without a physical area belongs to this branch's virtual General queue.
            $table->foreignId('area_id')->nullable();
            $table->foreign(['branch_id', 'area_id'])->references(['branch_id', 'id'])->on('work_areas');
            $table->index(['branch_id', 'area_id']);
            $table->string('destination');
            $table->string('inactive_area')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preparation_requests');
    }
};
