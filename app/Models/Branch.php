<?php

namespace App\Models;

use App\Enums\BranchState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property array<string, string|null>|null $location
 * @property string|null $time_zone
 * @property array<string, array{mode: string|null, periods: list<array{start: string, end: string}>}>|null $weekly_hours
 */
#[Fillable(['name', 'slug', 'is_active', 'uses_restaurant_name'])]
#[Hidden(['location', 'time_zone', 'weekly_hours'])]
class Branch extends Model
{
    public const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['location' => 'array', 'weekly_hours' => 'array'];
    }

    /** @return list<string> */
    public function missingProfileFields(Team $restaurant): array
    {
        if ($this->restaurant_id !== $restaurant->id) {
            throw new LogicException('The profile must belong to the selected restaurant.');
        }

        $missing = [];
        foreach (['country' => $restaurant->country, 'currency' => $restaurant->currency,
            'city' => $this->location['city'] ?? null, 'address or directions' => $this->location['address'] ?? null,
            'time zone' => $this->time_zone] as $field => $value) {
            if (blank($value)) {
                $missing[] = $field;
            }
        }
        $open = false;
        foreach (self::WEEKDAYS as $day) {
            $hours = $this->weekly_hours[$day] ?? null;
            if (! isset($hours['mode']) || ($hours['mode'] === 'periods' && ! $hours['periods'])) {
                $missing[] = 'weekly hours';

                return $missing;
            }
            $open = $open || $hours['mode'] !== 'closed';
        }
        if (! $open) {
            $missing[] = 'at least one open day';
        }

        return $missing;
    }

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
