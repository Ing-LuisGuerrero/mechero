<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->foreignId('zone_id')->nullable();
            $table->foreignId('draft_zone_id')->nullable();
            $table->foreignId('queued_zone_id')->nullable();
            foreach (['zone_id', 'draft_zone_id', 'queued_zone_id'] as $column) {
                $table->foreign(['branch_id', $column])->references(['branch_id', 'id'])->on('physical_zones');
            }
            $table->boolean('has_zone_draft')->default(false);
            $table->boolean('zone_queued')->default(false);
            $table->timestamp('zone_changed_at')->nullable();
        });
        Schema::table('branch_resource_periods', fn (Blueprint $table) => $table->json('physical_zones')->default('[]'));
    }

    public function down(): void
    {
        Schema::table('branch_resource_periods', fn (Blueprint $table) => $table->dropColumn('physical_zones'));
        Schema::table('dining_tables', function (Blueprint $table) {
            foreach (['zone_id', 'draft_zone_id', 'queued_zone_id'] as $column) {
                $table->dropForeign(['branch_id', $column]);
            }
        });
        Schema::table('dining_tables', fn (Blueprint $table) => $table->dropColumn([
            'zone_id', 'draft_zone_id', 'queued_zone_id', 'has_zone_draft', 'zone_queued', 'zone_changed_at',
        ]));
    }
};
