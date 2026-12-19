<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_checkout_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained();
            $table->integer('version');
            $table->unique(['bill_id', 'version']);
            $table->foreignId('changed_by')->constrained('team_members');
            $table->timestamp('changed_at', 6);
            $table->string('action');
            $table->char('currency', 3);
            $table->string('total');
            $table->json('discarded_lines')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_checkout_events');
    }
};
