<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained('teams')->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('category_id')->nullable();
            $table->foreign(['restaurant_id', 'category_id'])->references(['restaurant_id', 'id'])->on('categories');
            $table->decimal('price', 12, 2)->nullable();
            $table->json('published')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
