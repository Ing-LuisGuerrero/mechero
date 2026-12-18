<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_operations', function (Blueprint $table) {
            $table->foreignId('bill_id')->constrained();
            $table->uuid('operation');
            $table->primary(['bill_id', 'operation']);
            $table->char('fingerprint', 64);
            $table->string('issue')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_operations');
    }
};
