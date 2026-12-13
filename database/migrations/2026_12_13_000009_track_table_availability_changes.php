<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->boolean('draft_active')->nullable();
            $table->boolean('queued_active')->nullable();
        });
        Schema::table('branches', fn (Blueprint $table) => $table->unsignedBigInteger('table_queue_version')->default(0));
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('table_queue_version'));
        Schema::table('dining_tables', fn (Blueprint $table) => $table->dropColumn(['draft_active', 'queued_active']));
    }
};
