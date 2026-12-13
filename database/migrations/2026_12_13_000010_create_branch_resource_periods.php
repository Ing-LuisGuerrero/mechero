<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_resource_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->json('tables');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_resource_periods');
    }
};
