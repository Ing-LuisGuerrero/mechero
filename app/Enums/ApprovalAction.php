<?php

namespace App\Enums;

enum ApprovalAction: string
{
    case Confirm = 'confirm';
    case Dismiss = 'dismiss';
    case Retry = 'retry';
}
