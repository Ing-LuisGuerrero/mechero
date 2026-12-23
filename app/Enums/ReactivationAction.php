<?php

namespace App\Enums;

enum ReactivationAction: string
{
    case Send = 'send';
    case Replace = 'replace';
    case Resend = 'resend';
    case Cancel = 'cancel';
}
