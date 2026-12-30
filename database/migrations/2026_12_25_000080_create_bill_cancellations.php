<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_cancellations', function (Blueprint $table) {
            $table->foreignId('bill_id')->primary()->constrained();
            $table->foreignId('cancelled_by')->constrained('team_members');
            $table->timestamp('cancelled_at', 6);
            $table->string('reason');
            $table->text('note')->nullable();
            $table->json('discarded_lines');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_cancellations');
    }
};
