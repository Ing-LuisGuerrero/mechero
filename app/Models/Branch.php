<?php

namespace App\Models;

use App\Enums\BranchState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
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

    /**
     * @param  Collection<int, Branch>  $branches
     * @return array<int, string>
     */
    public static function labels(Collection $branches): array
    {
        $counts = $branches->countBy('name');

        return $branches->mapWithKeys(fn (Branch $branch) => [
            $branch->id => $branch->label($counts[$branch->name] > 1),
        ])->all();
    }

    public function label(?bool $ambiguous = null): string
    {
        $ambiguous ??= once(fn () => self::query()->where('restaurant_id', $this->restaurant_id)
            ->where('name', $this->name)->whereKeyNot($this->id)->exists());

        return $this->uses_restaurant_name || $ambiguous ? "$this->name /$this->slug" : $this->name;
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
