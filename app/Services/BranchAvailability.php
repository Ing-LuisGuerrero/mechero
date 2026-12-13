<?php

namespace App\Services;

use App\Enums\ActivationRequirement;
use App\Enums\BranchState;
use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\RoleSnapshot;
use App\Models\ServiceTerminal;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** DashboardSessions holds the restaurant lock across the review and the write. */
final readonly class BranchAvailability
{
    public function __construct(private EffectivePermissions $permissions, private AccountConfirmation $confirmation, private DatabaseClock $clock) {}

    /**
     * @param  iterable<Branch>  $branches
     * @return array<int, array{missing: list<string>, blockers: list<string>, activationRevision: string|null, suspensionRevision: string|null, serviceRoster: list<array{id: int, name: string, owner: bool}>|null}>
     */
    public function reviews(Team $restaurant, iterable $branches): array
    {
        $staffed = $this->permissions->hasAdministrativeEmployee($restaurant);
        $menu = $restaurant->publishedMenu();
        $menuRevision = array_filter($menu) ? hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR)) : null;
        $reviews = [];
        foreach ($branches as $branch) {
            $missing = $branch->missingProfileFields($restaurant);
            $blockers = [];
            if ($missing) {
                $blockers[] = ActivationRequirement::Profile->value;
            }
            if (! $staffed) {
                $blockers[] = ActivationRequirement::Staff->value;
            }
            if ($menuRevision === null) {
                $blockers[] = ActivationRequirement::Menu->value;
            }
            if (! $branch->table_service && ! $branch->takeaway) {
                $blockers[] = ActivationRequirement::Modes->value;
            }
            if ($branch->table_service && ! $branch->hasActiveTable()) {
                $blockers[] = ActivationRequirement::Table->value;
            }
            $serviceRoster = null;
            if ($branch->requires_access_review && $restaurant->withdrawn_at === null) {
                $serviceRoster = array_values($this->permissions->serviceEmployees($restaurant, $branch)
                    ->map(fn (Membership $member) => [
                        'id' => $member->id, 'name' => $member->user->name, 'owner' => $member->user_id === $restaurant->owner_id,
                    ])->sortBy('name')->all());
            }
            $activationRevision = null;
            if (! $blockers && $restaurant->withdrawn_at === null && ($branch->isInInitialSetup() || $branch->state() === BranchState::Suspended)) {
                $activationRevision = hash('sha256', json_encode([
                    $restaurant->only(['id', 'name', 'slug', 'country', 'currency']), $menuRevision,
                    $branch->getAttributes(), $branch->tables, $branch->zones, $branch->workAreas,
                    $branch->areaAssignments->map->getAttributes(), $serviceRoster,
                ], JSON_THROW_ON_ERROR));
            }
            $suspensionRevision = $this->suspensionRevision($restaurant, $branch);
            $reviews[$branch->id] = compact('missing', 'blockers', 'activationRevision', 'suspensionRevision', 'serviceRoster');
        }

        return $reviews;
    }

    private function suspensionRevision(Team $restaurant, Branch $branch): ?string
    {
        if ($restaurant->withdrawn_at !== null || $branch->state() !== BranchState::Active) {
            return null;
        }

        // The branch trigger advances terminal_version on every suspension, even if the branch reopens immediately.
        return hash('sha256', json_encode([
            $restaurant->only(['id', 'name', 'slug']),
            $branch->only(['id', 'name', 'slug', 'table_service', 'takeaway', 'terminal_version']),
        ], JSON_THROW_ON_ERROR));
    }

    public function suspend(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision): bool
    {
        $current = $restaurant->branches()->lockForUpdate()->findOrFail($branch->id);
        $management->require(ManagementAction::SuspendBranches, $current);
        if ($this->suspensionRevision($restaurant, $current) !== $revision) {
            return false;
        }

        $current->is_active = false;
        $current->suspended_at = now();
        $current->save();
        $this->endTerminalSessions($current);

        return true;
    }

    public function closureRevision(Team $restaurant, Branch $branch, int $headquartersId, int $headquartersVersion): ?string
    {
        if ($restaurant->withdrawn_at !== null || $branch->id === $headquartersId || $branch->state() === BranchState::Closed) {
            return null;
        }

        return hash('sha256', json_encode([
            'close', $restaurant->only(['id', 'name', 'slug']), $headquartersId, $headquartersVersion,
            $branch->only(['id', 'name', 'slug', 'terminal_version', 'closure_version']), $branch->state(),
        ], JSON_THROW_ON_ERROR));
    }

    public function close(
        Team $restaurant, Branch $branch, DashboardManagement $management, string $revision,
        #[SensitiveParameter] string $password, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode,
    ): bool {
        $current = $restaurant->branches()->lockForUpdate()->findOrFail($branch->id);
        $owner = $management->require(ManagementAction::CloseBranches, $current);
        $headquarters = DB::table('restaurant_headquarters')->where('restaurant_id', $restaurant->id)->sharedLock()->sole();
        if ($this->closureRevision($restaurant, $current, $headquarters->branch_id, $headquarters->version) !== $revision) {
            return false;
        }

        $this->confirmation->verify($owner, 'branch-closure', $password, $code, $recoveryCode);
        if ($current->is_active) {
            $current->suspended_at = now();
        }
        $current->is_active = false;
        $current->closed_at = now();
        $current->closure_version++;
        $current->save();
        $this->endTerminalSessions($current);

        return true;
    }

    /** @return array{name: string, slug: string, reopenedName: string, reopensAs: string, revision: string} */
    public function reopeningReview(Team $restaurant, Branch $branch): array
    {
        $reopensAs = $branch->suspended_at !== null || $branch->resource_period_started_at !== null ? BranchState::Suspended : BranchState::Pending;
        $review = [
            'name' => $branch->name, 'slug' => $branch->slug, 'reopensAs' => $reopensAs->value,
            'reopenedName' => $branch->uses_restaurant_name ? $restaurant->name : $branch->name,
        ];

        return $review + ['revision' => hash('sha256', json_encode([
            'reopen', $restaurant->only(['id', 'name', 'slug']), $branch->id, $branch->closure_version, $review,
        ], JSON_THROW_ON_ERROR))];
    }

    public function reopen(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision): bool
    {
        $current = $restaurant->branches()->lockForUpdate()->findOrFail($branch->id);
        $management->require(ManagementAction::ReopenBranches, $current);
        $review = $this->reopeningReview($restaurant, $current);
        if ($review['revision'] !== $revision) {
            return false;
        }

        $this->keepAffectedOffersBlocked($restaurant, $current);
        $current->name = $review['reopenedName'];
        $current->is_active = false;
        if ($review['reopensAs'] === BranchState::Suspended->value) {
            $current->suspended_at ??= now();
        }
        $current->closed_at = null;
        $current->requires_access_review = true;
        $current->save();

        return true;
    }

    // Once the branch is selectable again, its old offers still need an authorized replacement.
    private function keepAffectedOffersBlocked(Team $restaurant, Branch $branch): void
    {
        $roleIds = RoleSnapshot::query()->where('restaurant_id', $restaurant->id)->get(['id', 'grants'])
            ->filter(fn (RoleSnapshot $role) => $role->namesClosedBranch([$branch->id]))->modelKeys();
        if (! $roleIds) {
            return;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $pending = ['restaurant_id' => $restaurant->id, 'status' => 'pending', 'needs_replacement' => false];
        EmployeeInvitation::query()->where($pending)->where('expires_at', '>', $now)
            ->whereIn('role_snapshot_id', $roleIds)->update(['needs_replacement' => true]);
        $requests = EmployeeReactivation::query()->where($pending)->where('expires_at', '>', $now)->get(['id', 'role_ids']);
        EmployeeReactivation::query()->whereKey($requests->filter(fn (EmployeeReactivation $offer) => array_intersect($offer->role_ids, $roleIds) !== [])->modelKeys())
            ->update(['needs_replacement' => true]);
    }

    private function endTerminalSessions(Branch $branch): void
    {
        DB::table('terminal_employee_sessions')->whereIn('terminal_id',
            ServiceTerminal::query()->where('branch_id', $branch->id)->select('id'))->delete();
    }

    public function activate(Team $restaurant, Branch $branch, DashboardManagement $management, string $revision, bool $accessReviewed): bool
    {
        $current = $restaurant->branches()->with(['tables', 'zones', 'workAreas', 'areaAssignments'])->lockForUpdate()->findOrFail($branch->id);
        $action = $current->state() === BranchState::Suspended ? ManagementAction::ReactivateBranches : ManagementAction::ActivateBranches;
        $management->require($action, $current);
        if (($current->requires_access_review && ! $accessReviewed) || $this->reviews($restaurant, [$current])[$current->id]['activationRevision'] !== $revision) {
            return false;
        }

        if ($current->isInInitialSetup()) {
            $current->resource_period_started_at = now()->toImmutable();
        }
        $current->is_active = true;
        $current->suspended_at = null;
        $current->requires_access_review = false;
        $current->save();

        return true;
    }
}
