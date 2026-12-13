<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->timestamp('capacity_changed_at')->nullable();
            // A pending {people: null} clears capacity; a null column means no change.
            $table->json('draft_capacity')->nullable();
            $table->json('queued_capacity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', fn (Blueprint $table) => $table->dropColumn([
            'capacity', 'capacity_changed_at', 'draft_capacity', 'queued_capacity',
        ]));
    }
};
