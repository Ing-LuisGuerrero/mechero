<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retired_offer_attempts', function (Blueprint $table) {
            $table->uuid('attempt')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retired_offer_attempts');
    }
};
