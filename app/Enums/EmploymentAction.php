<?php

namespace App\Enums;

enum EmploymentAction: string
{
    case Deactivate = 'deactivated';
    case Terminate = 'terminated';
    case Depart = 'departed';

    public function endsEmployment(): bool
    {
        return $this !== self::Deactivate;
    }

    public function canApplyTo(EmploymentStatus $status): bool
    {
        return $status === EmploymentStatus::Active || ($this->endsEmployment() && $status === EmploymentStatus::Inactive);
    }
}
