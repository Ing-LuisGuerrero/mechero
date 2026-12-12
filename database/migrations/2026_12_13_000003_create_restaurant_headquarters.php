<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_headquarters', function (Blueprint $table) {
            $table->unsignedBigInteger('restaurant_id')->primary();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('version')->default(1);
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_headquarters');
    }
};
