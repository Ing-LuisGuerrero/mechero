<?php

namespace App\Models;

use App\Enums\BranchState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property array<string, string|null>|null $location
 * @property string|null $time_zone
 * @property array<string, array{mode: string|null, periods: list<array{start: string, end: string}>}>|null $weekly_hours
 */
#[Fillable(['name', 'slug', 'is_active', 'uses_restaurant_name'])]
#[Hidden(['location', 'time_zone', 'weekly_hours', 'table_service', 'takeaway', 'resource_period_started_at', 'tables'])]
class Branch extends Model
{
    public const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'location' => 'array', 'weekly_hours' => 'array',
            'table_service' => 'boolean', 'takeaway' => 'boolean', 'resource_period_started_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<DiningTable, $this> */
    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class)->orderBy('id');
    }

    public function isInInitialSetup(): bool
    {
        return $this->state() === BranchState::Pending && $this->resource_period_started_at === null;
    }

    public function selectServiceModes(bool $tableService, bool $takeaway): void
    {
        if (! $this->isInInitialSetup()) {
            throw new LogicException('Service modes can only be selected during initial setup.');
        }
        $this->table_service = $tableService;
        $this->takeaway = $takeaway;
        $this->save();
    }

    public function saveTableDraft(string $name, ?DiningTable $draft): void
    {
        if (! $this->isInInitialSetup() || ($draft && ($draft->branch_id !== $this->id || $draft->applied_at !== null))) {
            throw new LogicException('Only a draft at this branch can change during initial setup.');
        }
        $this->tables()->save(($draft ?? new DiningTable)->fill(['name' => $name]));
    }

    public function applyInitialTable(int $draftId): DiningTable
    {
        if (! $this->isInInitialSetup()) {
            throw new LogicException('An activated branch must wait for a resource cutoff.');
        }
        $draft = $this->tables()->whereNull('applied_at')->findOrFail($draftId);
        $draft->applied_at = now()->toImmutable();
        $draft->is_active = true;
        $draft->save();

        return $draft;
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
