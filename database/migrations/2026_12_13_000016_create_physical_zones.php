<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('physical_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unique(['branch_id', 'id']);
            $table->string('name')->nullable();
            $table->unique(['branch_id', 'name']);
            // A pending change with a null name means deletion.
            $table->boolean('has_draft')->default(false);
            $table->string('draft_name')->nullable();
            $table->boolean('is_queued')->default(false);
            $table->string('queued_name')->nullable();
            $table->timestamp('applied_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('physical_zones');
    }
};
