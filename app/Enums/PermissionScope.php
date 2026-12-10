<?php

namespace App\Enums;

enum PermissionScope: string
{
    case Restaurant = 'restaurant';
    case NamedBranches = 'named_branches';
    case AllBranches = 'all_branches';
}
