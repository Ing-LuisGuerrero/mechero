<?php

namespace App\Enums;

enum GuestCountResult: string
{
    case Updated = 'updated';
    case ApprovalRequired = 'approval_required';
    case Pending = 'pending';
    case Stale = 'stale';
    case Denied = 'denied';
    case Dismissed = 'dismissed';
}
