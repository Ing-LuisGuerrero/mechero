<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A sleeping terminal may have an employee selected but no session to delete.
        $endAccess = <<<'SQL'
            UPDATE branches SET terminal_version = terminal_version + 1 WHERE restaurant_id = NEW.id;
            DELETE FROM terminal_employee_sessions WHERE terminal_id IN (
                SELECT service_terminals.id FROM service_terminals
                JOIN branches ON branches.id = service_terminals.branch_id
                WHERE branches.restaurant_id = NEW.id
            );
            SQL;

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION end_restaurant_terminal_access() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN $endAccess RETURN NEW; END $$;
                CREATE TRIGGER end_restaurant_terminal_access AFTER UPDATE OF withdrawn_at ON teams
                FOR EACH ROW WHEN (OLD.withdrawn_at IS NULL AND NEW.withdrawn_at IS NOT NULL)
                EXECUTE FUNCTION end_restaurant_terminal_access()");
        } else {
            DB::unprepared("CREATE TRIGGER end_restaurant_terminal_access AFTER UPDATE OF withdrawn_at ON teams
                WHEN OLD.withdrawn_at IS NULL AND NEW.withdrawn_at IS NOT NULL BEGIN $endAccess END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER end_restaurant_terminal_access ON teams; DROP FUNCTION end_restaurant_terminal_access()');
        } else {
            DB::unprepared('DROP TRIGGER end_restaurant_terminal_access');
        }
    }
};
