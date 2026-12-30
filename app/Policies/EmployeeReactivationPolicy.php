<?php

namespace App\Policies;

use App\Models\EmployeeReactivation;
use App\Models\User;

class EmployeeReactivationPolicy
{
    public function accessAsRecipient(User $employee, EmployeeReactivation $offer): bool
    {
        return $employee->hasVerifiedEmail() && $offer->employee_id === $employee->id;
    }
}
