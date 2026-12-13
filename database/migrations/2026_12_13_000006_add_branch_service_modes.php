<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('table_service')->default(false);
            $table->boolean('takeaway')->default(false);
            $table->timestamp('resource_period_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['table_service', 'takeaway', 'resource_period_started_at']));
    }
};
