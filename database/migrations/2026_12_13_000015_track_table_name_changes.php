<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->string('draft_name')->nullable();
            $table->string('queued_name')->nullable();
            $table->timestamp('renamed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', fn (Blueprint $table) => $table->dropColumn(['draft_name', 'queued_name', 'renamed_at']));
    }
};
