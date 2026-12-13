<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->unique(['restaurant_id', 'id']));
        Schema::table('work_areas', fn (Blueprint $table) => $table->unique(['branch_id', 'id']));
        Schema::table('branch_resource_periods', fn (Blueprint $table) => $table->json('product_assignments')->default('[]'));
    }

    public function down(): void
    {
        Schema::table('branch_resource_periods', fn (Blueprint $table) => $table->dropColumn('product_assignments'));
        Schema::table('work_areas', fn (Blueprint $table) => $table->dropUnique(['branch_id', 'id']));
        Schema::table('products', fn (Blueprint $table) => $table->dropUnique(['restaurant_id', 'id']));
    }
};
