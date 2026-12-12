<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->string('country', 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('language', 2)->nullable();
            $table->string('date_format', 10)->nullable();
            $table->string('clock', 2)->nullable();
            $table->unique(['id', 'currency']);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('price', 13, 3)->nullable()->change();
            $table->string('currency', 3)->nullable();
            $table->foreign(['restaurant_id', 'currency'])->references(['id', 'currency'])->on('teams');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['restaurant_id', 'currency']);
            $table->dropColumn('currency');
            $table->decimal('price', 12, 2)->nullable()->change();
        });
        Schema::table('teams', function (Blueprint $table) {
            $table->dropUnique(['id', 'currency']);
            $table->dropColumn(['country', 'currency', 'language', 'date_format', 'clock']);
        });
    }
};
