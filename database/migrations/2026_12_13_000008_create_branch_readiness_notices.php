<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_readiness_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('restaurant_id');
            $table->unsignedBigInteger('branch_id');
            $table->foreign(['restaurant_id', 'branch_id'])->references(['restaurant_id', 'id'])->on('branches');
            $table->string('requirement');
            $table->timestamp('created_at', 6);
            $table->timestamp('deliver_at', 6)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_readiness_notices');
    }
};
