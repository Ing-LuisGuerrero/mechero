<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departure_owner_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('change_id')->unique()->constrained('employment_changes');
            $table->timestamp('created_at', 6);
            $table->timestamp('deliver_at', 6)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departure_owner_notices');
    }
};
