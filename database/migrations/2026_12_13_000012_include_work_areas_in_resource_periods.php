<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->renameColumn('table_queue_version', 'resource_queue_version'));
        Schema::table('branch_resource_periods', fn (Blueprint $table) => $table->json('work_areas')->default('[]'));
    }

    public function down(): void
    {
        Schema::table('branch_resource_periods', fn (Blueprint $table) => $table->dropColumn('work_areas'));
        Schema::table('branches', fn (Blueprint $table) => $table->renameColumn('resource_queue_version', 'table_queue_version'));
    }
};
