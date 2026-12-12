<?php

namespace App\Services;

use App\Enums\ManagementAction as Action;
use App\Enums\PermissionScope;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Valid only inside DashboardSessions::withAccess, under its account and restaurant locks. */
final readonly class DashboardManagement
{
    public function __construct(private Team $restaurant, private User $actor, private bool $writing) {}

    public function allows(Action $action, ?Branch $branch = null): bool
    {
        if ($this->restaurant->owner_id !== $this->actor->id
            || (! $action->isRead() && (! $this->writing || $this->restaurant->withdrawn_at !== null))) {
            return false;
        }

        return match ($action->ownerScope()) {
            PermissionScope::Restaurant => $branch === null,
            PermissionScope::AllBranches => $branch !== null && $this->restaurant->branches()->whereKey($branch->id)
                ->whereNull('permanently_closed_at')->sharedLock()->first(['id']) !== null,
            default => false,
        };
    }

    public function require(Action $action, ?Branch $branch = null): void
    {
        if (! $this->allows($action, $branch)) {
            throw new AuthorizationException;
        }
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
