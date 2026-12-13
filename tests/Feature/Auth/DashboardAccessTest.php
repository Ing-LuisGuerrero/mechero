<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAccess;
use App\Services\EmployeeAccessDirectory;
use App\Services\RoleAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->access = app(DashboardAccess::class);
    $this->owner = User::factory()->make();
    $this->owner->save();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Mechero');
    $this->useDashboard = fn (User $user) => $this->access->withAccess(
        $this->restaurant, $user, false,
        fn (User $actor, Team $restaurant) => [$actor->id, $restaurant->id],
    );
});

it('uses the explicit restaurant and account actor instead of the preferred restaurant', function () {
    $this->freshAccountAs($this->owner);
    $other = User::factory()->create();
    $foreign = app(CreateTeam::class)->handle($other, 'Other restaurant');
    $this->owner->forceFill(['current_team_id' => $foreign->id])->save();

    expect(($this->useDashboard)($this->owner))->toBe([$this->owner->id, $this->restaurant->id]);
    expect(fn () => $this->access->withAccess($foreign, $this->owner, false, fn () => 'unauthorized'))
        ->toThrow(AuthorizationException::class);
});

it('requires current active employment after account login', function (string $status) {
    $this->freshAccountAs($this->owner);
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => $status]);

    expect(fn () => ($this->useDashboard)($this->owner))->toThrow(AuthorizationException::class);
})->with(['inactive', 'terminated']);

it('rolls back protected writes when their operation rejects the action', function () {
    $this->freshAccountAs($this->owner);
    expect(fn () => $this->access->withAccess($this->restaurant, $this->owner, true, function () {
        $this->restaurant->categories()->create(['name' => 'Rejected category']);
        throw new DomainException('The reviewed action is no longer valid.');
    }))->toThrow(DomainException::class);
    $this->assertDatabaseMissing('categories', ['name' => 'Rejected category']);
});

describe('restaurant entry revocation', function () {
    beforeEach(function () {
        $this->employee = User::factory()->make();
        $this->employee->save();
        $this->restaurant->memberships()->create(['user_id' => $this->employee->id]);
        $this->roles = app(RoleAdministration::class);
        $this->createRole = function (RoleTemplate $template): RoleSnapshot {
            $scope = $template === RoleTemplate::EmployeeAdministrator ? PermissionScope::Restaurant : PermissionScope::AllBranches;
            $definition = new RoleDefinition($this->restaurant->id, $template->label(), $template, $scope);

            return $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        };
        $this->terminalRole = ($this->createRole)(RoleTemplate::TerminalAdministrator);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
    });

    it('requires fresh authentication after the final Dashboard grant is removed and restored', function () {
        $this->freshAccountAs($this->employee);
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);

        expect(fn () => ($this->useDashboard)($this->employee))->toThrow(AuthorizationException::class);
        $this->freshAccountAs($this->employee);
        expect(($this->useDashboard)($this->employee))->toBe([$this->employee->id, $this->restaurant->id]);
    });

    it('preserves another restaurant while revoking entry to the affected restaurant', function () {
        $otherRestaurant = app(CreateTeam::class)->handle($this->employee, 'Independent restaurant');
        $this->freshAccountAs($this->employee);
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        expect(array_column($this->access->restaurantChoices($this->employee), 'requiresLogin', 'slug'))
            ->toBe([$otherRestaurant->slug => false, $this->restaurant->slug => true]);
        expect(fn () => ($this->useDashboard)($this->employee))->toThrow(AuthorizationException::class);
        expect($this->access->withAccess($otherRestaurant, $this->employee, false, fn (User $actor) => $actor->id))->toBe($this->employee->id);
    });

    it('preserves Dashboard entry through overlapping grants while immediately denying a removed action', function () {
        $personnel = ($this->createRole)(RoleTemplate::EmployeeAdministrator);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $personnel);
        $this->freshAccountAs($this->employee);
        $directory = fn () => $this->access->withAccess($this->restaurant, $this->employee, false,
            fn (User $actor, Team $restaurant) => app(EmployeeAccessDirectory::class)->employees($restaurant, $actor));
        expect($directory())->toHaveCount(2);

        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $personnel);
        expect(($this->useDashboard)($this->employee))->toBe([$this->employee->id, $this->restaurant->id]);
        expect($directory)->toThrow(AuthorizationException::class);
    });

    it('does not treat a repeated removal or a later grant as another entry loss', function () {
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->freshAccountAs($this->employee);
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);

        expect(($this->useDashboard)($this->employee))->toBe([$this->employee->id, $this->restaurant->id]);
    });

    it('checks current grants for employment created after authentication without reviving a later entry loss', function () {
        $newEmployee = User::factory()->make();
        $newEmployee->save();
        $this->freshAccountAs($newEmployee);
        $this->restaurant->memberships()->create(['user_id' => $newEmployee->id]);
        $this->roles->assign($this->restaurant, $this->owner, $newEmployee, $this->terminalRole);
        expect(($this->useDashboard)($newEmployee))->toBe([$newEmployee->id, $this->restaurant->id]);

        $this->roles->remove($this->restaurant, $this->owner, $newEmployee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $newEmployee, $this->terminalRole);
        expect(fn () => ($this->useDashboard)($newEmployee))->toThrow(AuthorizationException::class);
    });

    it('preserves owner access when an ordinary entry-granting role is removed', function () {
        $this->roles->assign($this->restaurant, $this->owner, $this->owner, $this->terminalRole);
        $this->freshAccountAs($this->owner);
        $this->roles->remove($this->restaurant, $this->owner, $this->owner, $this->terminalRole);

        expect(($this->useDashboard)($this->owner))->toBe([$this->owner->id, $this->restaurant->id]);
    });
});
