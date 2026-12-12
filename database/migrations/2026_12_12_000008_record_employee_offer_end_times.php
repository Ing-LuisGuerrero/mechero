<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['employee_invitations', 'employee_reactivations'] as $offers) {
            Schema::table($offers, function (Blueprint $table) {
                $table->timestamp('ended_at', 6)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['employee_invitations', 'employee_reactivations'] as $offers) {
            Schema::table($offers, function (Blueprint $table) {
                $table->dropColumn('ended_at');
            });
        }
    }
};
