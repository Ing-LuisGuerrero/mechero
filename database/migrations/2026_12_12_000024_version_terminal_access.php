<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_terminals', fn (Blueprint $table) => $table->uuid('screen_version')->nullable());
        Schema::table('branches', fn (Blueprint $table) => $table->unsignedBigInteger('terminal_version')->default(0));
        // A terminal may sleep through an entire suspension. Record it even for a bulk branch update.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('CREATE OR REPLACE FUNCTION end_branch_terminal_access() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN NEW.terminal_version := OLD.terminal_version + 1; RETURN NEW; END $$;
                CREATE TRIGGER end_branch_terminal_access BEFORE UPDATE OF is_active ON branches
                FOR EACH ROW WHEN (OLD.is_active AND NOT NEW.is_active) EXECUTE FUNCTION end_branch_terminal_access()');
        } else {
            DB::unprepared('CREATE TRIGGER end_branch_terminal_access AFTER UPDATE OF is_active ON branches
                WHEN OLD.is_active AND NOT NEW.is_active BEGIN
                UPDATE branches SET terminal_version = OLD.terminal_version + 1 WHERE id = NEW.id; END');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER end_branch_terminal_access ON branches; DROP FUNCTION end_branch_terminal_access()');
        } else {
            DB::unprepared('DROP TRIGGER end_branch_terminal_access');
        }
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('terminal_version'));
        Schema::table('service_terminals', fn (Blueprint $table) => $table->dropColumn('screen_version'));
    }
};
