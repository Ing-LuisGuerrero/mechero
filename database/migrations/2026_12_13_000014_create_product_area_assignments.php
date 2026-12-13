<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_area_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('product_id');
            $table->foreignId('area_id')->nullable();
            $table->foreignId('draft_area_id')->nullable();
            $table->foreignId('queued_area_id')->nullable();
            $table->unique(['branch_id', 'product_id']);
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches')->cascadeOnDelete();
            $table->foreign(['restaurant_id', 'product_id'])->references(['restaurant_id', 'id'])->on('products');
            foreach (['area_id', 'draft_area_id', 'queued_area_id'] as $column) {
                $table->foreign(['branch_id', $column])->references(['branch_id', 'id'])->on('work_areas');
            }
            // A pending change to null explicitly removes an existing assignment.
            $table->boolean('has_draft')->default(false);
            $table->boolean('is_queued')->default(false);
            $table->timestamp('applied_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_area_assignments');
    }
};
