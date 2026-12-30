<?php

namespace App\Enums;

enum AreaCookiePurpose: string
{
    case Session = '';
    case PendingLogin = '_pending';
    case PasskeyChallenge = '_passkey';
    case RecentApprovers = '_approvers';
}
