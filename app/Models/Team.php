<?php

namespace App\Models;

use App\Concerns\GeneratesUniqueTeamSlugs;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Intl\Currencies;

/**
 * @property int $id
 * @property int $owner_id
 * @property string $name
 * @property string $slug
 * @property bool $is_personal
 * @property string|null $currency
 * @property string|null $country
 * @property array<string, string|null>|null $business_details
 * @property Carbon|null $withdrawn_at
 * @property string|null $reactivation_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User $owner
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, User> $members
 */
#[Fillable(['owner_id', 'name', 'slug', 'is_personal', 'withdrawn_at'])]
#[Hidden(['country', 'currency', 'language', 'clock', 'date_format', 'business_details', 'reactivation_version'])]
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use GeneratesUniqueTeamSlugs, HasFactory, SoftDeletes;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Team $team) {
            if (blank($team->slug)) {
                $team->slug = static::generateUniqueTeamSlug($team->name);
            }
        });

        static::updating(function (Team $team) {
            if ($team->isDirty('slug')) {
                throw new LogicException('A restaurant slug cannot change after creation.');
            }
        });

        static::updated(function (Team $team) {
            if ($team->wasChanged('name')) {
                $team->branches()->whereNull('closed_at')->where('uses_restaurant_name', true)->update(['name' => $team->name]);
            }
            if ($team->wasChanged('withdrawn_at') && $team->withdrawn_at !== null) {
                EmployeeInvitation::cancelPending($team->id);
                EmployeeReactivation::cancelPending($team->id);
            } elseif ($team->wasChanged('owner_id')) {
                EmployeeInvitation::cancelPending($team->id, $team->getOriginal('owner_id'));
                EmployeeReactivation::cancelPending($team->id);
            }
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get all members of this team.
     *
     * @return BelongsToMany<User, $this, Membership, 'pivot'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_members', 'team_id', 'user_id')
            ->using(Membership::class)
            ->withTimestamps();
    }

    public function employeeForMembership(int $membership): User
    {
        return $this->members()->wherePivot('id', $membership)->firstOrFail();
    }

    /**
     * Get all memberships for this team.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'restaurant_id');
    }

    public function currencyLocked(): bool
    {
        return $this->products()->whereNotNull('currency')->exists()
            || DB::table('bills')->join('dining_tables', 'dining_tables.id', '=', 'bills.dining_table_id')
                ->whereIn('dining_tables.branch_id', $this->branches()->select('id'))
                ->whereNull('visit_ended_at')
                ->whereExists(DB::table('order_lines')->whereColumn('bill_id', 'bills.id'))
                ->exists();
    }

    /**
     * Basic products share one published presentation and price across all branches.
     *
     * @return array<string, list<array<string, string|null>>>
     */
    public function publishedMenu(): array
    {
        $menu = array_fill_keys($this->categories()->orderBy('name')->pluck('name')->all(), []);
        foreach ($this->publishedOffers($menu)->sortBy('name') as $offer) {
            unset($offer['requires_preparation']);
            $menu[$offer['category']][] = $offer;
        }

        return $menu;
    }

    public function isOnlyPublishedOffer(Product $product): bool
    {
        $categories = array_fill_keys($this->categories()->pluck('name')->all(), []);
        $offers = $this->publishedOffers($categories);

        return $offers->count() === 1 && $offers->has($product->id);
    }

    /**
     * @param  array<string, array<mixed>>|null  $categories
     * @return \Illuminate\Support\Collection<int, array{name: string, category: string, price: string, description?: string|null, requires_preparation?: bool}>
     */
    public function publishedOffers(?array $categories = null): \Illuminate\Support\Collection
    {
        $currency = $this->currency;
        if ($currency === null) {
            return collect();
        }

        $categories ??= array_fill_keys($this->categories()->pluck('name')->all(), []);

        return $this->products()->where('currency', $currency)->whereNotNull('published')->orderBy('id')
            ->pluck('published', 'id')->filter(fn ($offer) => isset($categories[$offer['category']], $offer['price'])
                && Product::validPrice($offer['price'], $currency));
    }

    /** @return array{code: string, digits: int}|null */
    public function catalogCurrency(): ?array
    {
        return $this->currency === null ? null : ['code' => $this->currency, 'digits' => Currencies::getFractionDigits($this->currency)];
    }

    /** @return HasMany<Category, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class, 'restaurant_id');
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class, 'restaurant_id');
    }

    /** @return HasMany<Branch, $this> */
    public function activeBranches(): HasMany
    {
        return $this->branches()->where('is_active', true)->whereNull('closed_at');
    }

    /** @return array<int, string> */
    public function branchLabels(): array
    {
        return Branch::labels($this->branches()->orderBy('id')->get(['id', 'name', 'slug', 'uses_restaurant_name']));
    }

    /**
     * @param  array<string,string>  $stations
     * @return array<string,string>
     */
    public function ticketStationLabels(array $stations): array
    {
        $labels = once(fn () => $this->branches()->with('workAreas')->get()
            ->mapWithKeys(fn (Branch $branch) => $branch->ticketStations())->all());

        return array_replace($stations, array_intersect_key($labels, $stations));
    }

    /** @return list<array{name: string, slug: string}> */
    public function publicMenuBranches(): array
    {
        if ($this->withdrawn_at !== null) {
            return [];
        }
        $branches = $this->activeBranches()->orderBy('name')->orderBy('slug')->get();
        $labels = Branch::labels($branches);

        return array_values($branches->map(fn (Branch $branch) => ['name' => $labels[$branch->id], 'slug' => $branch->slug])->all());
    }

    public function createPendingBranch(string $slug, ?string $name = null): Branch
    {
        if ($this->withdrawn_at !== null || $this->is_personal) {
            throw new LogicException('Only a current restaurant can add a branch.');
        }

        return $this->branches()->create([
            'name' => $name ?? $this->name,
            'slug' => $slug,
            'uses_restaurant_name' => $name === null,
            'is_active' => false,
        ]);
    }

    public function renameBranch(Branch $branch, ?string $customName): void
    {
        $this->requireConfigurableBranch($branch);
        $branch->update(['name' => $customName ?? $this->name, 'uses_restaurant_name' => $customName === null]);
    }

    public function changeHeadquarters(Branch $branch, int $version): bool
    {
        $this->requireConfigurableBranch($branch);

        return DB::table('restaurant_headquarters')->where('restaurant_id', $this->id)
            ->where('version', $version)->where('branch_id', '!=', $branch->id)
            ->increment('version', 1, ['branch_id' => $branch->id]) === 1;
    }

    private function requireConfigurableBranch(Branch $branch): void
    {
        if ($branch->restaurant_id !== $this->id || $branch->closed_at !== null || $this->withdrawn_at !== null || $this->is_personal) {
            throw new LogicException('Only a current branch of this restaurant can be configured.');
        }
    }

    /** @return list<int> */
    public function closedBranchIds(): array
    {
        return array_values($this->branches()->whereNotNull('closed_at')->pluck('id')->all());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_personal' => 'boolean',
            'business_details' => 'array',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
