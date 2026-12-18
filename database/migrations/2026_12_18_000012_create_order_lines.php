<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained();
            $table->foreignId('round_id')->nullable();
            $table->foreign(['bill_id', 'round_id'])->references(['bill_id', 'id'])->on('order_rounds');
            $table->index(['bill_id', 'round_id']);
            $table->foreignId('product_id')->constrained();
            $table->string('name');
            $table->integer('version')->default(1);
            $table->integer('quantity');
            $table->text('note')->nullable();
            $table->timestamp('captured_at', 6);
            $table->char('currency', 3);
            $table->string('unit_price');
            $table->string('published_price_at_send')->nullable();
            $table->string('status')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lines');
    }
};
