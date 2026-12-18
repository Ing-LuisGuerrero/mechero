<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_order_numbers', function (Blueprint $table) {
            $table->foreignId('branch_id')->primary()->constrained();
            $table->bigInteger('last_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_order_numbers');
    }
};
