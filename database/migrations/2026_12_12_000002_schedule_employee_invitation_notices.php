<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_invitation_notices', function (Blueprint $table) {
            $table->timestamp('deliver_at', 6)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('employee_invitation_notices', function (Blueprint $table) {
            $table->dropIndex(['deliver_at']);
            $table->dropColumn(['deliver_at', 'attempts']);
        });
    }
};
