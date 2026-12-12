<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employment_changes', function (Blueprint $table) {
            $table->json('historical_role_ids')->nullable();
            $table->timestamp('retention_ends_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employment_changes', function (Blueprint $table) {
            $table->dropColumn(['historical_role_ids', 'retention_ends_at']);
        });
    }
};
