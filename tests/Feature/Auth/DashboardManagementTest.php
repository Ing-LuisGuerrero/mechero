<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\ManagementAction as Action;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAccess;
use App\Services\DashboardManagement;
use App\Services\EffectivePermissions;
use App\Services\RoleAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Restaurant');
    $this->freshAccountAs($this->owner);
    $this->north = $this->restaurant->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => false]);
    $this->south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $this->manage = fn (Closure $check, bool $write = true) => app(DashboardAccess::class)->withAccess($this->restaurant, auth()->user(), $write,
        fn (User $actor, Team $restaurant, DashboardManagement $management) => $check($management));
});

it('grants the active owner exactly the approved shared and local actions without activating a pending branch', function () {
    $local = [Action::ViewBranchConfigurationAndReadiness, Action::EditBranchConfiguration, Action::ActivateBranches,
        Action::SuspendBranches, Action::ReactivateBranches, Action::CloseBranches,
        Action::ViewBranchResources, Action::ConfigureTables,
        Action::ConfigurePhysicalZones, Action::ConfigureWorkAreas, Action::AssignProductWorkAreas,
        Action::ViewBranchMenuConfiguration, Action::EditBranchCatalogPrices, Action::SetBranchCatalogEnablement,
        Action::EditBranchProductSchedules, Action::ManageBranchSoldOutState, Action::PublishBranchCommercialChanges,
        Action::DiscardBranchCommercialChanges];
    $closed = [Action::ViewClosedBranches, Action::ReopenBranches];
    $this->south->forceFill(['is_active' => false, 'closed_at' => now()])->save();
    ($this->manage)(function (DashboardManagement $access) use ($local, $closed) {
        expect(Action::cases())->toHaveCount(42);
        foreach (Action::cases() as $action) {
            expect($access->allows($action))->toBe(! in_array($action, [...$local, ...$closed, Action::ReactivateRestaurant], true))
                ->and($access->allows($action, $this->north))->toBe(in_array($action, $local, true))
                ->and($access->allows($action, $this->south))->toBe(in_array($action, $closed, true));
        }
    });
    expect(app(EffectivePermissions::class)->hasAvailableServiceAccess($this->restaurant, $this->owner, $this->north))->toBeFalse();
});

it('grants no management actions through all three templates and full delegation', function () {
    $employee = User::factory()->create();
    $this->restaurant->memberships()->create(['user_id' => $employee->id]);
    $roles = app(RoleAdministration::class);
    $ids = [];
    foreach (RoleTemplate::cases() as $template) {
        $definition = new RoleDefinition($this->restaurant->id, 'Manager', $template,
            match ($template) {
                RoleTemplate::EmployeeAdministrator => PermissionScope::Restaurant,
                RoleTemplate::CustomService => ['floor:view' => ['scope' => 'all_branches', 'branches' => []]],
                default => PermissionScope::AllBranches,
            });
        $role = $roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($this->restaurant, $this->owner, $employee, $role);
        $ids[] = $role->id;
    }
    $roles->setDelegationList($this->restaurant, $this->owner, $employee, $ids,
        $roles->delegationList($this->restaurant, $this->owner, $employee)['revision']);
    $this->freshAccountAs($employee);
    ($this->manage)(function (DashboardManagement $access) {
        foreach (Action::cases() as $action) {
            expect($access->allows($action))->toBeFalse()->and($access->allows($action, $this->south))->toBeFalse();
        }
    });
});

it('requires the complete shared and branch review to :dataset commercial changes', function (bool $discard) {
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $foreign = $other->branches()->create(['name' => 'North', 'slug' => 'north']);
    $review = fn (bool $shared, array $branches) => ($this->manage)(function (DashboardManagement $access) use ($shared, $branches, $discard) {
        $access->requireCommercialReview($shared, $branches, $discard);
        $this->restaurant->categories()->create(['name' => 'Would commit']);
    });
    expect(fn () => $review(true, [$this->north, $foreign]))->toThrow(AuthorizationException::class);
    $this->south->forceFill(['closed_at' => now()])->save();
    expect(fn () => $review(true, [$this->north, $this->south]))->toThrow(AuthorizationException::class);
    $this->assertDatabaseEmpty('categories');
    $review(false, [$this->north]);
    $this->assertDatabaseCount('categories', 1);
})->with(['publish' => false, 'discard' => true]);

it('refuses business changes in read transactions and after withdrawal while allowing catalog review', function () {
    $check = function (DashboardManagement $access) {
        expect($access->allows(Action::ViewSharedCatalog))->toBeTrue()
            ->and($access->allows(Action::CreateCategories))->toBeFalse()
            ->and($access->allows(Action::ManageBranchSoldOutState, $this->south))->toBeFalse();
    };
    ($this->manage)($check, false);
    $this->restaurant->update(['withdrawn_at' => now()]);
    ($this->manage)($check);
    ($this->manage)(function (DashboardManagement $access) {
        foreach (Action::cases() as $action) {
            if (! $action->isRead()) {
                expect($access->allows($action))->toBe($action === Action::ReactivateRestaurant);
            }
        }
    });
    ($this->manage)(fn (DashboardManagement $access) => expect($access->allows(Action::ReactivateRestaurant))->toBeFalse(), false);
});
