<?php

namespace App\Enums;

enum DashboardEntry: string
{
    case Unavailable = 'unavailable';
    case RequiresLogin = 'requires_login';
    case Available = 'available';
}
