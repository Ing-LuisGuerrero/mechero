<?php

namespace App\Enums;

/** Stored starter-kit labels only. Ownership and permission grants are independent. */
enum TeamRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';
}
