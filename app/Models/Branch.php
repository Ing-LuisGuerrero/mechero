<?php

namespace App\Models;

use App\Enums\BranchState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'slug', 'is_active'])]
class Branch extends Model
{
    public $timestamps = false;

    public function state(): BranchState
    {
        return match (true) {
            $this->permanently_closed_at !== null => BranchState::Closed,
            (bool) $this->is_active => BranchState::Active,
            $this->suspended_at !== null => BranchState::Suspended,
            default => BranchState::Pending,
        };
    }
}
