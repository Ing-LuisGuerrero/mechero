<?php

namespace App\Services;

use App\Enums\ManagementAction as Action;
use App\Enums\PermissionScope;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Valid only inside DashboardSessions::withAccess, under its account and restaurant locks. */
final readonly class DashboardManagement
{
    public function __construct(private Team $restaurant, private User $actor, private bool $writing) {}

    private function authorizedOwner(Action $action): bool
    {
        if ($this->restaurant->owner_id !== $this->actor->id) {
            return false;
        }
        if ($action->isRead()) {
            return true;
        }

        return $this->writing && ($action === Action::ReactivateRestaurant
            ? $this->restaurant->withdrawn_at !== null
            : $this->restaurant->withdrawn_at === null);
    }

    /** @return HasMany<Branch, Team> */
    public function branchesFor(Action $action): HasMany
    {
        if ($action->ownerScope() !== PermissionScope::AllBranches || ! $this->authorizedOwner($action)) {
            throw new AuthorizationException;
        }

        $branches = $this->restaurant->branches();

        return match ($action) {
            Action::ViewClosedBranches, Action::ReopenBranches => $branches->whereNotNull('closed_at'),
            default => $branches->whereNull('closed_at'),
        };
    }

    public function allows(Action $action, ?Branch $branch = null): bool
    {
        if (! $this->authorizedOwner($action)) {
            return false;
        }

        return match ($action->ownerScope()) {
            PermissionScope::Restaurant => $branch === null,
            PermissionScope::AllBranches => $branch !== null && $this->branchesFor($action)->whereKey($branch->id)->sharedLock()->first(['id']) !== null,
            default => false,
        };
    }

    public function require(Action $action, ?Branch $branch = null): User
    {
        if (! $this->allows($action, $branch)) {
            throw new AuthorizationException;
        }

        return $this->actor;
    }

    /** @param list<Branch> $branches All local changes in the server-side draft, never a client selection. */
    public function requireCommercialReview(bool $shared, array $branches, bool $discard): void
    {
        if (! $shared && $branches === []) {
            throw new AuthorizationException;
        }
        if ($shared) {
            $this->require(Action::ViewSharedCatalog);
            $this->require($discard ? Action::DiscardSharedCommercialChanges : Action::PublishSharedCommercialChanges);
        }
        foreach ($branches as $branch) {
            $this->require(Action::ViewBranchMenuConfiguration, $branch);
            $this->require($discard ? Action::DiscardBranchCommercialChanges : Action::PublishBranchCommercialChanges, $branch);
        }
    }
}
