<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dashboard_sessions', function (Blueprint $table) {
            $table->json('employment_versions')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('dashboard_sessions', function (Blueprint $table) {
            $table->dropColumn('employment_versions');
        });
    }
};
