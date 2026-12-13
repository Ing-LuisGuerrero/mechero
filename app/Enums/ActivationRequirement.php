<?php

namespace App\Enums;

enum ActivationRequirement: string
{
    case Profile = 'profile';
    case Staff = 'staff';
    case Menu = 'menu';
    case Modes = 'modes';
    case Table = 'table';

    public function label(): string
    {
        return match ($this) {
            self::Profile => 'Complete branch profile',
            self::Staff => 'Active administrator',
            self::Menu => 'Published menu with at least one priced item',
            self::Modes => 'At least one service mode',
            self::Table => 'At least one active table for table service',
        };
    }
}
