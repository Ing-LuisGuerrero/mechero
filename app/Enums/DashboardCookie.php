<?php

namespace App\Enums;

enum DashboardCookie: string
{
    case Session = 'dashboard';
    case PendingLogin = 'dashboard_pending';
    case PasskeyChallenge = 'dashboard_passkey';
}
