<?php

namespace App\Models;

use App\Enums\BranchState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['name', 'slug', 'is_active', 'uses_restaurant_name'])]
class Branch extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (Branch $branch) {
            if ($branch->isDirty(['slug', 'restaurant_id'])) {
                throw new LogicException('A branch cannot change its restaurant or permanent slug.');
            }
        });
    }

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
