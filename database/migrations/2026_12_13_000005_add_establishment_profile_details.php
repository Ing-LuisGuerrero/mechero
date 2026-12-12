<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->json('business_details')->nullable();
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->json('location')->nullable();
            $table->string('time_zone')->nullable();
            $table->json('weekly_hours')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['location', 'time_zone', 'weekly_hours']);
        });
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn('business_details');
        });
    }
};
