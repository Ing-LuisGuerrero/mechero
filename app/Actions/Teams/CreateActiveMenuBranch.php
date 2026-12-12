<?php

namespace App\Actions\Teams;

use App\Models\Team;
use App\Services\EffectivePermissions;
use DomainException;
use Illuminate\Support\Facades\DB;

final class CreateActiveMenuBranch
{
    public function __construct(private EffectivePermissions $permissions) {}

    public function handle(Team $restaurant, string $slug, string $name): void
    {
        DB::transaction(function () use ($restaurant, $slug, $name) {
            // Employment and role changes take the same restaurant row for update.
            $current = Team::query()->where('is_personal', false)->sharedLock()->findOrFail($restaurant->id);
            if ($current->withdrawn_at !== null) {
                throw new DomainException('A withdrawn restaurant cannot activate a branch.');
            }
            if (! $this->permissions->hasAdministrativeEmployee($current)) {
                throw new DomainException('An active owner or employee administrator is required to activate a branch.');
            }

            $current->branches()->create(['slug' => $slug, 'name' => $name, 'is_active' => true]);
        });
    }
}
