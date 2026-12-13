<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\ManagementAction;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/** DashboardSessions holds the account, restaurant and session locks through confirmation. */
final readonly class RestaurantAvailability
{
    public function __construct(private EmployeeAccessDirectory $directory, private AccountConfirmation $confirmation, private DatabaseClock $clock) {}

    /** @return array{revision: string, invitations: int, reactivations: int, employees: list<array<string, mixed>>, closedBranchIds: list<int>} */
    public function review(Team $restaurant, DashboardManagement $management, int $session): array
    {
        $owner = $management->require(ManagementAction::ViewRestaurantConfiguration);
        $branches = $restaurant->branches()->orderBy('id')->get();
        $invitations = $reactivations = $employees = [];
        if ($restaurant->withdrawn_at === null) {
            $now = $this->clock->now()->format('Y-m-d H:i:s.u');
            $pending = fn (string $table) => DB::table($table)->where('restaurant_id', $restaurant->id)
                ->where('status', 'pending')->where('expires_at', '>', $now)->orderBy('id')->pluck('revision', 'id')->all();
            $invitations = $pending('employee_invitations');
            $reactivations = $pending('employee_reactivations');
        } else {
            $employees = $this->returningEmployees($restaurant, $owner);
        }
        $revision = hash_hmac('sha256', json_encode([
            $session, $owner->loginFingerprint(), $restaurant->only(['id', 'name', 'slug', 'owner_id', 'withdrawn_at', 'reactivation_version']),
            $branches->map(fn (Branch $branch) => [$branch->id, $branch->name, $branch->slug, $branch->state(), $branch->closure_version, $branch->terminal_version]),
            $invitations, $reactivations, $employees,
        ], JSON_THROW_ON_ERROR), config('app.key'));

        return ['revision' => $revision, 'invitations' => count($invitations), 'reactivations' => count($reactivations),
            'employees' => $employees, 'closedBranchIds' => array_values($branches->whereNotNull('closed_at')->map(fn (Branch $branch) => $branch->id)->all())];
    }

    /** @return list<array<string, mixed>> */
    private function returningEmployees(Team $restaurant, User $owner): array
    {
        $ownerId = $restaurant->memberships()->where('user_id', $owner->id)->value('id');
        $delegations = DB::table('role_delegations')->where('restaurant_id', $restaurant->id)
            ->orderBy('role_snapshot_id')->get()->groupBy('membership_id');
        $catalog = $delegations->isEmpty() ? [] : array_column($this->directory->catalog($restaurant, $owner)['roles'], null, 'id');
        $employees = [];
        foreach ($this->directory->employees($restaurant, $owner) as $employee) {
            if ($employee['status'] !== EmploymentStatus::Active->value) {
                continue;
            }
            $id = $employee['membership_id'];
            $delegated = [];
            foreach ($delegations->get($id, []) as $entry) {
                $delegated[] = $catalog[$entry->role_snapshot_id];
            }
            $employees[] = ['id' => $id, 'name' => $employee['name'], 'owner' => $id === $ownerId, 'roles' => $employee['roles'], 'delegated' => $delegated];
        }

        return $employees;
    }

    public function confirm(
        Team $restaurant, DashboardManagement $management, int $session, bool $reactivate, string $revision,
        #[SensitiveParameter] string $password, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode,
    ): bool {
        $owner = $management->require($reactivate ? ManagementAction::ReactivateRestaurant : ManagementAction::WithdrawRestaurant);
        if (! hash_equals($this->review($restaurant, $management, $session)['revision'], $revision)) {
            return false;
        }
        $this->confirmation->verify($owner, 'restaurant-availability', $password, $code, $recoveryCode);

        // A withdrawal may already be on record with active branches. Never expose them on return.
        $now = $this->clock->now();
        $restaurant->activeBranches()->update(['is_active' => false, 'suspended_at' => $now]);
        $restaurant->fill(['withdrawn_at' => $reactivate ? null : $now]);
        if ($reactivate) {
            $restaurant->reactivation_version = (string) Str::uuid();
            $restaurant->branches()->whereNull('closed_at')->update(['requires_access_review' => true]);
            $restaurant->memberships()->where('status', EmploymentStatus::Active)->toBase()
                ->update(['service_employment_version' => $restaurant->reactivation_version]);
        }
        $restaurant->save();

        return true;
    }
}
