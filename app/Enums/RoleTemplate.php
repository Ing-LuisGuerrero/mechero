<?php

namespace App\Enums;

enum RoleTemplate: string
{
    case ServiceAccess = 'service_access';
    case TerminalAdministrator = 'terminal_administrator';
    case EmployeeAdministrator = 'employee_administrator';

    public function label(): string
    {
        return match ($this) {
            self::ServiceAccess => 'Service access',
            self::TerminalAdministrator => 'Terminal administrator',
            self::EmployeeAdministrator => 'Employee administrator',
        };
    }

    /** @return list<AccessPermission> */
    public function permissions(): array
    {
        return match ($this) {
            self::ServiceAccess => [AccessPermission::AccessService],
            self::TerminalAdministrator => [
                AccessPermission::AccessDashboard, AccessPermission::ViewTerminals,
                AccessPermission::AuthorizeTerminals, AccessPermission::RevokeTerminals,
            ],
            self::EmployeeAdministrator => [
                AccessPermission::AccessDashboard, AccessPermission::ViewRoles,
                AccessPermission::ViewEmployees, AccessPermission::InviteEmployees,
                AccessPermission::ViewInvitations, AccessPermission::AdministerInvitations,
                AccessPermission::AssignRoles, AccessPermission::RemoveRoles,
            ],
        };
    }
}
