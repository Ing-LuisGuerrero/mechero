<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained();
            $table->foreignId('bill_id')->constrained();
            $table->foreignId('sent_by')->constrained('team_members');
            $table->timestamp('sent_at', 6);
            $table->string('review', 64);
            $table->integer('number');
            $table->bigInteger('order_number');
            $table->unique(['branch_id', 'order_number']);
            $table->unique(['bill_id', 'number']);
            $table->unique(['bill_id', 'review']);
            $table->unique(['bill_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_rounds');
    }
};
