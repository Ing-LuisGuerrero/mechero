<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('uses_restaurant_name')->default(false);
            $table->unique(['restaurant_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique(['restaurant_id', 'id']);
            $table->dropColumn('uses_restaurant_name');
        });
    }
};
