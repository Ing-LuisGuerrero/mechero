<?php

namespace App\Enums;

/** Restaurant pages that can be reopened after sign-in without resuming a form or action. */
enum DashboardDestination: string
{
    case Home = 'dashboard';
    case Establishment = 'establishment.index';
    case Employees = 'employees';
    case Roles = 'roles';
    case Invitations = 'employee-invitations.index';
    case Terminals = 'terminal-management';
}
