<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('employee_deactivations', 'employment_changes');
        Schema::table('employment_changes', function (Blueprint $table) {
            $table->string('event')->default('deactivated');
        });
    }

    public function down(): void
    {
        if (DB::table('employment_changes')->where('event', '!=', 'deactivated')->exists()) {
            throw new LogicException('Cannot represent terminations as deactivations.');
        }
        Schema::table('employment_changes', function (Blueprint $table) {
            $table->dropColumn('event');
        });
        Schema::rename('employment_changes', 'employee_deactivations');
    }
};
