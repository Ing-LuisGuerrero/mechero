<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeReferences(true);
    }

    public function down(): void
    {
        $this->changeReferences(false);
    }

    private function changeReferences(bool $nullable): void
    {
        // SQLite rebuilds these tables for a nullability change and loses partial index predicates.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX pending_employee_invitation');
            DB::statement('DROP INDEX pending_reactivation');
        }
        foreach ([
            'team_members' => ['user_id'],
            'employee_invitations' => ['inviter_id', 'authorizer_id'],
            'employee_invitation_notices' => ['actor_id'],
            'employee_reactivations' => ['owner_id', 'employee_id'],
        ] as $name => $references) {
            Schema::table($name, function (Blueprint $table) use ($references, $nullable) {
                foreach ($references as $column) {
                    $table->unsignedBigInteger($column)->nullable($nullable)->change();
                }
            });
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX pending_employee_invitation ON employee_invitations (restaurant_id, email) WHERE status = 'pending'");
            DB::statement("CREATE UNIQUE INDEX pending_reactivation ON employee_reactivations (membership_id) WHERE status = 'pending'");
        }
    }
};
