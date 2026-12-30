<?php

namespace App\Enums;

enum ExecutionLevel: string
{
    case Allowed = 'allowed';
    case RequiresApproval = 'requires_approval';
    case Denied = 'denied';
}
