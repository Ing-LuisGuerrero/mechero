<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->renameColumn('permanently_closed_at', 'closed_at');
            $table->unsignedBigInteger('closure_version')->default(0);
            $table->boolean('requires_access_review')->default(false);
        });
        foreach (['employee_invitations', 'employee_reactivations'] as $offers) {
            Schema::table($offers, fn (Blueprint $table) => $table->boolean('needs_replacement')->default(false));
        }
    }

    public function down(): void
    {
        foreach (['employee_invitations', 'employee_reactivations'] as $offers) {
            Schema::table($offers, fn (Blueprint $table) => $table->dropColumn('needs_replacement'));
        }
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['closure_version', 'requires_access_review']);
            $table->renameColumn('closed_at', 'permanently_closed_at');
        });
    }
};
