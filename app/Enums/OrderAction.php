<?php

namespace App\Enums;

enum OrderAction: string
{
    case View = 'view';
    case Add = 'add';
    case Edit = 'edit';
    case Remove = 'remove';
    case Send = 'send';
}
