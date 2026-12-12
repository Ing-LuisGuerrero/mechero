<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_terminals', function (Blueprint $table) {
            $table->string('browser_hash', 64)->nullable()->unique();
            $table->string('generation', 12)->nullable();
        });
        Schema::table('terminal_pairings', function (Blueprint $table) {
            $table->string('source_generation', 12)->nullable();
            $table->string('provisional_hash', 64);
        });
    }

    public function down(): void
    {
        Schema::table('terminal_pairings', fn (Blueprint $table) => $table->dropColumn(['source_generation', 'provisional_hash']));
        Schema::table('service_terminals', function (Blueprint $table) {
            $table->dropUnique(['browser_hash']);
            $table->dropColumn(['browser_hash', 'generation']);
        });
    }
};
