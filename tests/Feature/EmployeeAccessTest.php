<?php

use App\Actions\Teams\CreateTeam;
use App\Data\EmploymentConfirmation;
use App\Data\RoleDefinition;
use App\Enums\AccessPermission as Permission;
use App\Enums\EmploymentAction;
use App\Enums\EmploymentStatus;
use App\Enums\ExecutionLevel;
use App\Enums\PermissionScope as Scope;
use App\Enums\RoleTemplate as Template;
use App\Models\Membership;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAccess;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\EmployeeAccessDirectory;
use App\Services\EmployeeInvitations;
use App\Services\EmployeeLifecycle;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

function employeeAt(Team $restaurant): User
{
    $user = User::factory()->make();
    $user->save();
    $restaurant->memberships()->create(['user_id' => $user->id]);

    return $user;
}

beforeEach(function () {
    $this->owner = User::factory()->make();
    $this->owner->save();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Mechero', headquartersSlug: 'north');
    $this->north = $this->restaurant->branches()->sole();
    $this->north->update(['name' => 'North', 'uses_restaurant_name' => false, 'is_active' => true]);
    $this->south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $this->employee = employeeAt($this->restaurant);
    $this->roles = app(RoleAdministration::class);
    $this->permissions = app(EffectivePermissions::class);
    $this->createRole = function (Template $template, Scope $scope, array $ids = [], string $name = 'Role'): RoleSnapshot {
        $definition = new RoleDefinition($this->restaurant->id, $name, $template, $scope, $ids);

        return $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    };
});

it('traces protected and assigned Service grants independently as branches and roles change', function () {
    $team = $this->restaurant;
    $entry = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $definition = new RoleDefinition($team->id, 'Role', Template::CustomService, [
        'floor:view' => ['scope' => 'named_branches', 'branches' => [$this->north->id]],
    ]);
    $floor = $this->roles->create($team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($team, $this->owner, $this->employee, $entry);
    $this->roles->assign($team, $this->owner, $this->employee, $floor);
    $this->roles->assign($team, $this->owner, $this->owner, $floor);
    $team->createPendingBranch('west', 'West');
    $url = route('employees', $team);
    $this->dashboardAs($this->owner, $team)->get($url)->assertInertia(fn ($page) => $page
        ->where('employees.0.serviceSources.0.sources.floor:view', ['owner', $floor->id])
        ->where('employees.1.serviceSources.0.sources.floor:view', [$floor->id])
        ->where('employees.1.serviceSources.2.name', 'West')
        ->where('employees.1.serviceSources.2.sources', [
            'service:access' => [$entry->id], 'floor:view' => [], 'bills:view' => [], 'bills:open' => [], 'bills:update-guests' => [],
            'bills:approve-guest-updates' => [], 'orders:take' => [], 'bills:view-own-history' => [], 'bills:view-any-history' => [],
            'bills:request-payment' => [], 'bills:resume-ordering' => [], 'bills:cancel-own-empty' => [], 'bills:cancel-any-empty' => [],
        ]));
    $this->roles->remove($team, $this->owner, $this->owner, $floor);
    $this->get($url)->assertInertia(fn ($page) => $page
        ->where('employees.0.serviceSources.0.sources.floor:view', ['owner'])
        ->where('employees.0.serviceSources.2.sources', [
            'service:access' => ['owner'], 'floor:view' => ['owner'], 'bills:view' => ['owner'], 'bills:open' => ['owner'], 'bills:update-guests' => ['owner'],
            'bills:approve-guest-updates' => ['owner'], 'orders:take' => ['owner'], 'bills:view-own-history' => ['owner'], 'bills:view-any-history' => ['owner'],
            'bills:request-payment' => ['owner'], 'bills:resume-ordering' => ['owner'], 'bills:cancel-own-empty' => ['owner'], 'bills:cancel-any-empty' => ['owner'],
        ]));
});

it('combines guest levels by branch independently of approval authority and protected owner access', function () {
    $team = $this->restaurant;
    $grant = function (string $name, array $grants) use ($team) {
        $role = new RoleDefinition($team->id, $name, Template::CustomService, $grants);
        $snapshot = $this->roles->create($team, $this->owner, $role, $role->revision(), (string) Str::uuid());
        $this->roles->assign($team, $this->owner, $this->employee, $snapshot);

        return $snapshot;
    };
    $level = fn ($branch) => $this->permissions->level($team, $this->employee, Permission::UpdateGuestCount, $branch);
    $limited = $grant('Waiter', [
        'bills:update-guests' => ['scope' => 'all_branches', 'branches' => [], 'level' => 'requires_approval'],
        'bills:approve-guest-updates' => ['scope' => 'named_branches', 'branches' => [$this->south->id]],
    ]);
    $direct = $grant('Lead', ['bills:update-guests' => ['scope' => 'named_branches', 'branches' => [$this->north->id]]]);
    $west = $team->createPendingBranch('west', 'West');
    expect($level($this->north))->toBe(ExecutionLevel::Allowed)
        ->and($level($this->south))->toBe(ExecutionLevel::RequiresApproval)
        ->and($level($west))->toBe(ExecutionLevel::RequiresApproval)
        ->and($this->permissions->has($team, $this->employee, Permission::UpdateGuestCount, $this->south))->toBeFalse()
        ->and($this->permissions->has($team, $this->employee, Permission::ApproveGuestUpdates, $this->north))->toBeFalse()
        ->and($this->permissions->has($team, $this->employee, Permission::ApproveGuestUpdates, $this->south))->toBeTrue();
    $this->roles->remove($team, $this->owner, $this->employee, $direct);
    expect($level($this->north))->toBe(ExecutionLevel::RequiresApproval);
    $this->roles->remove($team, $this->owner, $this->employee, $limited);
    expect($level($this->north))->toBe(ExecutionLevel::Denied);
    $this->roles->assign($team, $this->owner, $this->owner, $limited);
    $this->roles->remove($team, $this->owner, $this->owner, $limited);
    foreach ([Permission::UpdateGuestCount, Permission::ApproveGuestUpdates] as $permission) {
        expect($this->permissions->has($team, $this->owner, $permission, $west))->toBeTrue();
    }
});

it('checks proposed floor gaps against all remaining roles and protected grants at each open branch', function () {
    $team = $this->restaurant;
    $definition = new RoleDefinition($team->id, 'Reader', Template::CustomService, [
        'service:access' => ['scope' => 'named_branches', 'branches' => [$this->north->id]],
        'floor:view' => ['scope' => 'named_branches', 'branches' => [$this->north->id, $this->south->id]],
    ]);
    $reader = $this->roles->create($team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $url = fn (User $user) => route('assignments.edit', [$team, $this->permissions->activeEmployment($team, $user)->id]);
    $this->dashboardAs($this->owner, $team)->get($url($this->owner))->assertInertia(fn ($page) => $page->where('roles.0.floorWithoutEntry', []));
    $edit = $url($this->employee);
    $review = $this->get($edit)->assertInertia(fn ($page) => $page->where('roles.0.floorWithoutEntry', ['South']));
    $data = ['revision' => $review->inertiaProps('revision')];
    $this->put("$edit/$reader->id", $data)->assertSessionHasNoErrors();
    $this->put("$edit/$reader->id", $data)->assertSessionHasErrors('assignment');
    $has = fn (Permission $permission, $branch) => $this->permissions->has($team, $this->employee, $permission, $branch);
    expect($has(Permission::AccessService, $this->north))->toBeTrue()->and($has(Permission::ViewFloor, $this->north))->toBeTrue()
        ->and($has(Permission::AccessService, $this->south))->toBeFalse()->and($has(Permission::ViewFloor, $this->south))->toBeTrue()
        ->and($has(Permission::AccessDashboard, null))->toBeFalse();
    $this->get($edit)->assertInertia(fn ($page) => $page->where('roles.0.assigned', true)->where('roles.1.floorWithoutEntry', []));
    $this->roles->assign($team, $this->owner, $this->employee, $south);
    $this->get($edit)->assertInertia(fn ($page) => $page->where('roles.1.floorWithoutEntry', ['South']));
    expect($has(Permission::AccessService, $this->south))->toBeTrue();
    $this->roles->assign($team, $this->owner, $this->employee, $all);
    $this->get($edit)->assertInertia(fn ($page) => $page->where('roles.1.floorWithoutEntry', [])->where('roles.2.floorWithoutEntry', []));
    $this->roles->remove($team, $this->owner, $this->employee, $all);
    $this->delete("$edit/$south->id", ['revision' => $this->get($edit)->inertiaProps('revision')])->assertSessionHasNoErrors();
    expect($has(Permission::AccessService, $this->south))->toBeFalse()->and($has(Permission::AccessService, $this->north))->toBeTrue()
        ->and($has(Permission::ViewFloor, $this->south))->toBeTrue();
    $this->south->forceFill(['closed_at' => now(), 'is_active' => false])->save();
    $this->get($edit)->assertInertia(fn ($page) => $page->where('closedBranchIds', [$this->south->id])
        ->where('roles.0.removable', true)->where('roles.1.id', $all->id));
    $this->roles->remove($team, $this->owner, $this->employee, $reader);
    expect(fn () => $this->roles->assign($team, $this->owner, $this->employee, $reader))->toThrow(DomainException::class);
});

it('requires a fresh floor review when branches change before confirmation', function (bool $remove, string $change, array $expected) {
    $team = $this->restaurant;
    $definition = new RoleDefinition($team->id, 'Reader', Template::CustomService, [
        'service:access' => ['scope' => 'named_branches', 'branches' => [$this->north->id]],
        'floor:view' => ['scope' => 'all_branches', 'branches' => []],
    ]);
    $reader = $this->roles->create($team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $entry = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    if ($remove) {
        $this->roles->assign($team, $this->owner, $this->employee, $reader);
        $this->roles->assign($team, $this->owner, $this->employee, $entry);
    }
    if ($change === 'reopen') {
        $this->south->forceFill(['closed_at' => now(), 'is_active' => false])->save();
    }

    $url = route('assignments.edit', [$team, $this->permissions->activeEmployment($team, $this->employee)->id]);
    $role = $remove ? $entry : $reader;
    $confirm = fn (string $revision) => $remove ? $this->delete("$url/$role->id", compact('revision')) : $this->put("$url/$role->id", compact('revision'));
    $review = function (array $missing) use ($url, $role) {
        $page = $this->get($url)->assertOk();
        expect(collect($page->inertiaProps('roles'))->sole('id', $role->id)['floorWithoutEntry'])->toBe($missing);

        return $page->inertiaProps('revision');
    };
    $this->dashboardAs($this->owner, $team);
    $original = $review($change === 'reopen' ? [] : ['South']);
    match ($change) {
        'create' => $team->createPendingBranch('west', 'West'),
        'rename' => $team->renameBranch($this->south, 'Harbor'),
        'close' => $this->south->forceFill(['closed_at' => now(), 'is_active' => false])->save(),
        'reopen' => $this->south->forceFill(['closed_at' => null])->save(),
    };
    $confirm($original)->assertRedirect($url)->assertSessionHasErrors('assignment');
    expect($this->permissions->roles($team, $this->employee)->modelKeys())->toEqualCanonicalizing($remove ? [$reader->id, $entry->id] : []);
    $confirm($review($expected))->assertRedirect($url)->assertSessionHasNoErrors();
    expect($this->permissions->roles($team, $this->employee)->modelKeys())->toBe([$reader->id]);
})->with([true, false])->with([
    ['create', ['South', 'West']], ['rename', ['Harbor']], ['close', []], ['reopen', ['South']],
]);

it('keeps named floor access fixed when all-branch entry expands and another role covers only North', function () {
    $team = $this->restaurant;
    $definition = new RoleDefinition($team->id, 'Reader', Template::CustomService, [
        'service:access' => ['scope' => 'all_branches', 'branches' => []],
        'floor:view' => ['scope' => 'named_branches', 'branches' => [$this->south->id]],
    ]);
    $reader = $this->roles->create($team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $this->roles->assign($team, $this->owner, $this->employee, $north);
    $west = $team->createPendingBranch('west', 'West');
    $url = route('assignments.edit', [$team, $this->permissions->activeEmployment($team, $this->employee)->id]);
    $page = $this->dashboardAs($this->owner, $team)->get($url)->assertInertia(fn ($page) => $page->where('roles.0.floorWithoutEntry', []));
    $this->put("$url/$reader->id", ['revision' => $page->inertiaProps('revision')])->assertSessionHasNoErrors();
    expect($this->permissions->has($team, $this->employee, Permission::AccessService, $west))->toBeTrue()
        ->and($this->permissions->has($team, $this->employee, Permission::ViewFloor, $west))->toBeFalse()
        ->and($this->permissions->has($team, $this->employee, Permission::ViewFloor, $this->south))->toBeTrue();
});

it('keeps floor authority separate from entry, administration and delegation', function () {
    $team = $this->restaurant;
    $admin = employeeAt($team);
    $this->roles->assign($team, $this->owner, $admin, ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant));
    $this->roles->assign($team, $this->owner, $admin, ($this->createRole)(Template::ServiceAccess, Scope::AllBranches));
    $definition = new RoleDefinition($team->id, 'Floor', Template::CustomService, ['floor:view' => ['scope' => 'all_branches', 'branches' => []]]);
    $floor = $this->roles->create($team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $delegate = fn (array $ids) => $this->roles->setDelegationList($team, $this->owner, $admin, $ids, $this->roles->delegationList($team, $this->owner, $admin)['revision']);
    $delegate([$floor->id]);
    $url = route('assignments.edit', [$team, $this->permissions->activeEmployment($team, $this->employee)->id]);
    $this->dashboardAs($admin, $team)->get(route('employees', $team))->assertInertia(fn ($page) => $page
        ->missing('employees.0.serviceSources')->missing('employees.1.serviceSources')->missing('employees.2.serviceSources'));
    $review = $this->get($url)->assertInertia(fn ($page) => $page->missing('serviceSources')->where('roles.0.floorWithoutEntry', ['North', 'South']));
    $delegate([]);
    $this->put("$url/$floor->id", ['revision' => $review->inertiaProps('revision')])->assertForbidden();
    $future = $team->branches()->create(['name' => 'West', 'slug' => 'west']);
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $other->members()->attach($this->employee);
    expect($this->permissions->has($team, $admin, Permission::ViewFloor, $future))->toBeFalse()
        ->and($this->permissions->has($team, $this->employee, Permission::ViewFloor, $future))->toBeFalse()
        ->and($this->permissions->has($team, $this->owner, Permission::ViewFloor, $future))->toBeTrue()
        ->and($this->permissions->has($team, $this->owner, Permission::ViewFloor, $other->branches()->sole()))->toBeFalse();
    $this->roles->assign($team, $this->owner, $this->employee, $floor);
    expect($this->permissions->has($other, $this->employee, Permission::ViewFloor, $other->branches()->sole()))->toBeFalse();
    $team->members()->updateExistingPivot($this->owner, ['status' => 'inactive']);
    expect($this->permissions->has($team, $this->owner, Permission::ViewFloor, $future))->toBeFalse();
});

it('requires fresh personal Service authentication only where the last branch grant was lost', function () {
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    foreach ([$north, $south] as $role) {
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    }
    $service = app(PersonalServiceSessions::class);
    $login = fn () => $service->authenticateWithPassword($this->employee->email, 'password');
    $read = fn ($credential, $branch) => $service->withAccess($this->restaurant, $branch, $credential,
        fn ($user, $restaurant, $destination) => [$user->id, $restaurant->id, $destination->name]);
    $old = $login();
    expect($service->destinations($old))->toBe([['name' => 'Mechero', 'slug' => $this->restaurant->slug, 'branches' => [
        ['id' => $this->north->id, 'name' => 'North'], ['id' => $this->south->id, 'name' => 'South'],
    ]]]);
    expect($read($old, $this->north))->toBe([$this->employee->id, $this->restaurant->id, 'North']);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $north);
    expect(fn () => $read($old, $this->north))->toThrow(AuthorizationException::class);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    expect(fn () => $read($old, $this->north))->toThrow(AuthorizationException::class)
        ->and($read($old, $this->south)[2])->toBe('South')
        ->and($read($login(), $this->north)[2])->toBe('North');
    expect($service->destinations($old)[0]['branches'])->toBe([['id' => $this->south->id, 'name' => 'South']]);
    $this->south->update(['is_active' => false]);
    expect($service->destinations($old))->toBe([]);
    expect(fn () => $read($old, $this->south))->toThrow(AuthorizationException::class);
});

it('shows only current area choices without entering a remembered restaurant or branch', function () {
    config(['auth.allow_insecure_dashboard' => true]);
    $role = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $other = app(CreateTeam::class)->handle($this->employee, 'Other restaurant');
    $page = $this->freshAccountAs($this->employee)->get(route('teams.index'))->assertOk();
    $choices = collect($page->inertiaProps('teams'))->keyBy('id');
    expect($choices[$this->restaurant->id]['dashboard'])->toBe('unavailable')
        ->and($choices[$this->restaurant->id]['serviceBranches'])->toBe(['North'])
        ->and($choices[$other->id]['dashboard'])->toBe('available')
        ->and($choices[$other->id]['serviceBranches'])->toBe([]);
    $this->north->update(['is_active' => false]);
    $choices = collect($this->get(route('teams.index'))->inertiaProps('teams'))->keyBy('id');
    expect($choices[$this->restaurant->id]['serviceBranches'])->toBe([]);
    $this->get(route('dashboard', $other))->assertOk();
    $this->get(route('dashboard', $this->restaurant))->assertForbidden();
});

it('lets an employee leave once with fresh MFA and notifies both parties without affecting another restaurant', function () {
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $other = app(CreateTeam::class)->handle($this->employee, 'Other restaurant');
    $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['one-use']))])->save();
    $url = route('teams.leave', $this->restaurant);
    $review = $this->freshAccountAs($this->employee)->get($url)->assertInertia(fn ($page) => $page->component('settings/departure')
        ->where('requiresMfa', true)->where('restaurant.name', 'Mechero')->where('employee.name', $this->employee->name))->inertiaProps('employee');
    $data = $review + ['confirmed' => true, 'password' => 'password'];
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->delete($url, $data)->assertSessionHasErrors('password');
    $this->delete($url, $data + ['recovery_code' => 'wrong'])->assertSessionHasErrors('password')->assertSessionMissing('_old_input');
    $data['recovery_code'] = 'one-use';
    $this->delete($url, $data + ['reason' => 'private'])->assertSessionHasErrors('reason');
    expect($this->employee->refresh()->recoveryCodes())->toBe(['one-use']);
    $this->delete($url, $data)->assertRedirect(route('teams.index'))->assertSessionHasNoErrors();
    $this->delete($url, $data)->assertRedirect(route('teams.index'))->assertSessionHasNoErrors();
    $this->get($url)->assertRedirect(route('teams.index'));
    expect($this->employee->refresh()->recoveryCodes())->not->toContain('one-use')
        ->and(app(DashboardAccess::class)->restaurantChoices($this->employee))->toBe([$other->only('name', 'slug') + ['requiresLogin' => false]]);
    $this->assertDatabaseHas('role_assignments', ['membership_id' => $review['membership'], 'role_snapshot_id' => $role->id]);
    $this->assertDatabaseCount('employment_changes', 1);
    $this->artisan('employees:deliver')->assertSuccessful();
    $this->artisan('employees:deliver')->assertSuccessful();
    $messages = Mail::mailer()->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    foreach ($messages as $sent) {
        $message = $sent->getOriginalMessage();
        expect($message->getTo())->toHaveCount(1);
        $bodies[$message->getTo()[0]->getAddress()] = $message->getTextBody();
    }
    expect($bodies[$this->employee->email])->toBe('You left Mechero.')
        ->and($bodies[$this->owner->email])->toBe("Employee #{$review['membership']} left Mechero.");
    $invitations = app(EmployeeInvitations::class);
    $newRole = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $id = $invitations->issue($this->restaurant, $this->owner, $this->employee->email, $newRole->id, (string) Str::uuid());
    $offer = $invitations->review($this->restaurant, $this->employee, $id);
    $invitations->respond($this->restaurant, $this->employee, $id, $offer['revision'], true);
    $this->delete($url, $data)->assertRedirect(route('teams.index'));
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$newRole->id]);
    $departure = DB::table('employment_changes')->sole();
    expect(json_decode($departure->historical_role_ids))->toBe([$role->id])
        ->and($departure->retention_ends_at)->not->toBeNull();
});

it('rejects a departure from a different session, restaurant, changed employment or newly protected owner', function () {
    $other = app(CreateTeam::class)->handle($this->owner, 'Other restaurant');
    $other->members()->attach($this->employee);
    $url = route('teams.leave', $this->restaurant);
    $data = $this->actingAs($this->employee)->get($url)->inertiaProps('employee') + ['password' => 'password', 'confirmed' => true];
    $original = session()->getId();
    $this->delete($url, $data)->assertSessionHasErrors('employment');
    $this->withCookie(config('session.cookie'), $original)->delete(route('teams.leave', $other), $data)->assertSessionHasErrors('employment');
    $this->permissions->activeEmployment($this->restaurant, $this->employee)->update(['status' => EmploymentStatus::Inactive]);
    $this->delete($url, $data)->assertSessionHasErrors('employment');
    $this->restaurant->update(['owner_id' => $this->employee->id]);
    $this->get($url)->assertForbidden();
    $this->delete($url, $data)->assertForbidden();
    $this->assertDatabaseCount('employment_changes', 0);
});

it('reveals only the latest change note to the current owner in the original Dashboard context', function () {
    $admin = employeeAt($this->restaurant);
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $admin, $role);
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $note = route('owner-note', [$this->restaurant, $member->id]);
    $deactivate = route('deactivation.review', [$this->restaurant, $member->id]);
    $this->dashboardAs($this->owner, $this->restaurant)->get($note)->assertNotFound();
    $review = $this->get($deactivate)->inertiaProps('employee');
    $this->post($deactivate, $review + ['confirmed' => true, 'reason' => 'Private'])->assertSessionHasNoErrors();
    $this->get($note)->assertExactJson(['note' => 'Private'])->assertHeader('Cache-Control', 'no-store, private');
    $this->withHeader('X-Dashboard-Context', 'old')->get($note)->assertForbidden();
    $this->dashboardAs($admin, $this->restaurant)->get($note)->assertForbidden()->assertDontSee('Private');
    $terminate = route('termination.review', [$this->restaurant, $member->id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($terminate)->inertiaProps('employee');
    $this->post($terminate, $review + ['confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    $this->get($note)->assertExactJson(['note' => null]);
});

it('transfers note access to the new owner and rejects the former owner’s deactivation retry', function () {
    $lifecycle = app(EmployeeLifecycle::class);
    $team = $this->restaurant;
    $successor = employeeAt($team);
    $id = $this->permissions->activeEmployment($team, $this->employee)->id;
    $review = $lifecycle->review($team, $this->owner, EmploymentAction::Deactivate, $id, 'session')['employee'];
    $input = new EmploymentConfirmation($review['attempt'], $review['revision'], reason: 'Private');
    $deactivate = fn () => $lifecycle->confirm($team, $this->owner, EmploymentAction::Deactivate, $id, 'session', $input);
    $note = fn (User $actor) => $lifecycle->ownerNote($team, $actor, $id);
    expect($deactivate())->toBeTrue()->and($note($this->owner))->toBe('Private')
        ->and(fn () => $note($successor))->toThrow(AuthorizationException::class);

    $team->fresh()->update(['owner_id' => $successor->id]);

    expect(fn () => $note($this->owner))->toThrow(AuthorizationException::class)
        ->and($deactivate)->toThrow(AuthorizationException::class)
        ->and($note($successor))->toBe('Private');
    $this->assertDatabaseCount('employment_changes', 1);
});

it('keeps owner notes available after withdrawal only for memberships in that restaurant', function () {
    $other = app(CreateTeam::class)->handle($this->owner, 'Other restaurant');
    $other->members()->attach($this->employee);
    $deactivate = function (Team $restaurant, string $reason): int {
        $id = $this->permissions->activeEmployment($restaurant, $this->employee)->id;
        $url = route('deactivation.review', [$restaurant, $id]);
        $review = $this->dashboardAs($this->owner, $restaurant)->get($url)->assertOk()->inertiaProps('employee');
        $this->post($url, $review + ['confirmed' => true, 'reason' => $reason])->assertSessionHasNoErrors();

        return $id;
    };
    $foreign = $deactivate($other, 'Other note');
    $this->get(route('owner-note', [$other, $foreign]))->assertOk()->assertExactJson(['note' => 'Other note']);

    app()->forgetScopedInstances();
    $local = $deactivate($this->restaurant, 'Local note');
    $this->withdrawRestaurant($this->restaurant);
    expect($this->restaurant->fresh()->withdrawn_at)->not->toBeNull();

    $this->get(route('owner-note', [$this->restaurant, $local]))->assertOk()->assertExactJson(['note' => 'Local note']);
    $this->get(route('owner-note', [$this->restaurant, $foreign]))->assertNotFound()->assertDontSee('Other note');
});

it('deactivates a personnel administrator once without affecting other restaurants or exposing the owner note', function (bool $withdrawn) {
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $other = app(CreateTeam::class)->handle($this->employee, 'Other restaurant');
    $access = app(DashboardAccess::class);
    $this->freshAccountAs($this->employee);
    $employeeVersions = session('dashboard_entry_versions', []);
    expect($access->restaurantChoices($this->employee))->toHaveCount(2);
    $membership = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    if ($withdrawn) {
        $this->restaurant->update(['withdrawn_at' => now()]);
    }
    $url = route('deactivation.review', [$this->restaurant, $membership->id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn ($page) => $page->component('employment-change')
        ->missing('auth')->missing('teams')->where('employee.name', $this->employee->name))->inertiaProps('employee');
    $data = $review + ['confirmed' => true, 'reason' => str_repeat('é', 1000)];
    $this->post($url, $data)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasNoErrors();
    $this->post($url, $data)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasNoErrors();
    $this->get($url)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasErrors('employment');
    expect($membership->refresh()->status)->toBe(EmploymentStatus::Inactive)
        ->and($membership->dashboard_entry_version)->toBe(1)
        ->and($this->employee->belongsToTeam($this->restaurant))->toBeFalse()
        ->and($this->permissions->activeEmployment($this->restaurant, $this->employee))->toBeNull();
    $this->assertDatabaseHas('role_assignments', ['membership_id' => $membership->id, 'role_snapshot_id' => $role->id]);
    $event = DB::table('employment_changes')->sole();
    expect(Crypt::decryptString($event->reason))->toBe($data['reason']);
    $this->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page
        ->where('employees.1.role_state', 'historical')->missing('employees.1.reason'));
    $this->artisan('employees:deliver')->assertSuccessful();
    $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($email->getTo()[0]->getAddress())->toBe($this->employee->email)
        ->and($email->getTextBody())->toBe('Your employee access at Mechero was deactivated.');
    $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->missing('members'));
    $this->actingAs($this->employee)->withSession(['dashboard_entry_versions' => $employeeVersions]);
    expect($access->restaurantChoices($this->employee))->toBe([$other->only('name', 'slug') + ['requiresLogin' => false]]);
    $this->freshAccountAs($this->employee)->post(route('teams.switch', $this->restaurant))->assertForbidden();
    $membership->update(['status' => EmploymentStatus::Active]);
    $this->dashboardAs($this->owner, $this->restaurant)->post($url, $data)->assertRedirect(route('employees', $this->restaurant));
    $this->actingAs($this->employee)->withSession(['dashboard_entry_versions' => $employeeVersions]);
    expect($membership->refresh()->status)->toBe(EmploymentStatus::Active)
        ->and(array_column($access->restaurantChoices($this->employee), 'requiresLogin', 'slug'))
        ->toBe([$this->restaurant->slug => true, $other->slug => false]);
    $this->assertDatabaseCount('employment_changes', 1);
})->with([false, true]);

it('denies personnel administrators and protects owner and foreign employments during :dataset', function (string $action) {
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $target = employeeAt($this->restaurant);
    $url = fn ($id) => route($action.'.review', [$this->restaurant, $id]);
    $local = $url($this->permissions->activeEmployment($this->restaurant, $target)->id);
    $this->dashboardAs($this->employee, $this->restaurant)->get($local)->assertForbidden();
    $this->post($local, ['confirmed' => true])->assertForbidden();
    $protected = $url($this->permissions->activeEmployment($this->restaurant, $this->owner)->id);
    $this->dashboardAs($this->owner, $this->restaurant)->get($protected)->assertForbidden();
    $this->post($protected)->assertForbidden();
    $foreign = app(CreateTeam::class)->handle($this->owner, 'Elsewhere');
    $this->get($url($foreign->memberships()->first()->id))->assertNotFound();
    $this->assertDatabaseCount('employment_changes', 0);
})->with(['deactivation', 'termination']);

it('hides and denies employment changes without blocking role assignments or reactivation', function () {
    $team = $this->restaurant;
    $active = $this->permissions->activeEmployment($team, $this->employee);
    $inactive = $team->memberships()->create(['user_id' => User::factory()->create()->id, 'status' => EmploymentStatus::Inactive]);
    Gate::before(fn (User $user, string $ability) => $ability === 'manageEmployment' ? false : null);

    $this->dashboardAs($this->owner, $team)->get(route('employees', $team))->assertInertia(fn ($page) => $page
        ->where('canManageEmployment', false)->has('assignmentTargets', 2)->where('reactivationTargets', [$inactive->id]));
    $unavailable = fn ($page) => $page->component('auth/dashboard-unavailable')->missing('employee')->missing('currentTeam')->missing('dashboard');
    foreach (['deactivation', 'termination'] as $action) {
        $this->get(route($action.'.review', [$team, 0]))->assertForbidden()->assertInertia($unavailable);
        $this->post(route($action.'.store', [$team, $active->id]))->assertForbidden()->assertInertia($unavailable)->assertSessionHasNoErrors();
    }
    $this->get(route('owner-note', [$team, $inactive->id]))->assertForbidden()->assertExactJson(['message' => 'Owner note unavailable.']);
    $this->get(route('reactivation.edit', [$team, $inactive->id]))->assertOk();
    $this->assertDatabaseEmpty('employment_changes');
});

it('rechecks the supplied owner’s permission for reviews, confirmations, retries and private notes', function () {
    $this->actingAs($this->employee);
    $lifecycle = app(EmployeeLifecycle::class);
    $team = $this->restaurant;
    $member = $this->permissions->activeEmployment($team, $this->employee);
    $review = fn (EmploymentAction $action) => $lifecycle->review($team, $this->owner, $action, $member->id, 'session')['employee'];
    $deactivation = $review(EmploymentAction::Deactivate);
    $input = new EmploymentConfirmation($deactivation['attempt'], $deactivation['revision'], reason: 'Private');
    $deactivate = fn () => $lifecycle->confirm($team, $this->owner, EmploymentAction::Deactivate, $member->id, 'session', $input);
    $note = fn () => $lifecycle->ownerNote($team, $this->owner, $member->id);
    expect($deactivate())->toBeTrue()->and($note())->toBe('Private');
    $termination = $review(EmploymentAction::Terminate);
    $confirmation = new EmploymentConfirmation($termination['attempt'], $termination['revision'], password: 'password');

    Gate::before(fn (User $user, string $ability) => $user->is($this->owner) && $ability === 'manageEmployment' ? false : null);

    expect(fn () => $lifecycle->authorize($team, $this->owner, EmploymentAction::Terminate, $member->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $review(EmploymentAction::Terminate))->toThrow(AuthorizationException::class)
        ->and(fn () => $lifecycle->confirm($team, $this->owner, EmploymentAction::Terminate, $member->id, 'session', $confirmation))->toThrow(AuthorizationException::class)
        ->and($deactivate)->toThrow(AuthorizationException::class)
        ->and($note)->toThrow(AuthorizationException::class);
    expect($member->refresh()->status)->toBe(EmploymentStatus::Inactive);
    $this->assertDatabaseCount('employment_changes', 1);
});

it('rejects a reviewed employment change outside Dashboard after :dataset', function (string $change) {
    $lifecycle = app(EmployeeLifecycle::class);
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $review = $lifecycle->review($this->restaurant, $this->owner, EmploymentAction::Deactivate, $member->id, 'session')['employee'];
    $input = new EmploymentConfirmation($review['attempt'], $review['revision']);
    match ($change) {
        'ownership' => $this->restaurant->fresh()->update(['owner_id' => employeeAt($this->restaurant)->id]),
        'employment' => $this->permissions->activeEmployment($this->restaurant, $this->owner)->update(['status' => EmploymentStatus::Inactive]),
        'verification' => $this->owner->fresh()->forceFill(['email_verified_at' => null])->save(),
    };

    expect(fn () => $lifecycle->confirm($this->restaurant, $this->owner, EmploymentAction::Deactivate, $member->id, 'session', $input))
        ->toThrow(AuthorizationException::class);
    expect($member->refresh()->status)->toBe(EmploymentStatus::Active);
    $this->assertDatabaseEmpty('employment_changes');
})->with(['ownership transfer' => 'ownership', 'owner suspension' => 'employment', 'loss of email verification' => 'verification']);

it('requires explicit confirmation and rejects private note overflow, changed targets and newer activations', function () {
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $url = route('deactivation.review', [$this->restaurant, $member->id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('employee');
    $this->post($url, $review)->assertSessionHasErrors('confirmed');
    $data = $review + ['confirmed' => true];
    $this->post($url, $data + ['reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason')->assertSessionMissing('_old_input.reason');
    $other = $this->permissions->activeEmployment($this->restaurant, employeeAt($this->restaurant));
    $this->post(route('deactivation.store', [$this->restaurant, $other->id]), $data)->assertSessionHasErrors('employment');
    $member->increment('dashboard_entry_version');
    $this->post($url, $data)->assertSessionHasErrors('employment');
    $this->assertDatabaseCount('employment_changes', 0);
    expect($member->refresh()->status)->toBe(EmploymentStatus::Active)->and($other->refresh()->status)->toBe(EmploymentStatus::Active);
});

it('requires fresh password confirmation to terminate :dataset employment and never repeats it after a return', function (string $status) {
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $member->update(['status' => $status]);
    $url = route('termination.review', [$this->restaurant, $member->id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertOk()->inertiaProps('employee');
    expect($review['status'])->toBe($status);
    $data = $review + ['confirmed' => true, 'reason' => 'Confidential note'];
    $this->withSession(['auth.password_confirmed_at' => time()])->post($url, $data)->assertSessionHasErrors('password');
    $this->post($url, $data + ['password' => 'incorrect'])->assertSessionHasErrors('password')->assertSessionMissing('_old_input');
    expect($member->refresh()->status->value)->toBe($status);
    $data['password'] = 'password';
    $this->post($url, $data)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasNoErrors();
    expect($member->refresh()->status)->toBe(EmploymentStatus::Terminated)
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeFalse();
    $this->assertDatabaseHas('role_assignments', ['membership_id' => $member->id, 'role_snapshot_id' => $role->id]);
    $this->artisan('employees:deliver')->assertSuccessful();
    $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($email->getTo()[0]->getAddress())->toBe($this->employee->email)
        ->and($email->getTextBody())->toBe('Your employee access at Mechero was terminated.');

    $invitations = app(EmployeeInvitations::class);
    $newRole = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $id = $invitations->issue($this->restaurant, $this->owner, $this->employee->email, $newRole->id, (string) Str::uuid());
    $this->post($url, $data)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasNoErrors();
    $this->get($url)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasErrors('employment');
    $offer = $invitations->review($this->restaurant, $this->employee, $id);
    $invitations->respond($this->restaurant, $this->employee, $id, $offer['revision'], true);
    $this->post($url, $data)->assertRedirect(route('employees', $this->restaurant))->assertSessionHasNoErrors();
    expect($member->refresh()->status)->toBe(EmploymentStatus::Active)
        ->and($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$newRole->id]);
    $this->assertDatabaseCount('employment_changes', 1);
})->with(['active', 'inactive']);

it('keeps each employment period’s roles and original deadline when an employee returns and leaves again', function () {
    $now = CarbonImmutable::parse('2028-02-29 23:58:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(function () use (&$now) {
        return $now;
    });
    $this->app->instance(DatabaseClock::class, $clock);
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $service);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $deactivate = route('deactivation.review', [$this->restaurant, $member->id]);
    $terminate = route('termination.review', [$this->restaurant, $member->id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($deactivate)->inertiaProps('employee');
    $this->post($deactivate, $review + ['confirmed' => true, 'reason' => 'Private'])->assertSessionHasNoErrors();
    expect(DB::table('employment_changes')->sole()->retention_ends_at)->toBeNull();

    $now = $now->addMinute();
    $data = $this->get($terminate)->inertiaProps('employee') + ['confirmed' => true, 'password' => 'password'];
    $this->post($terminate, $data)->assertSessionHasNoErrors();
    $invitations = app(EmployeeInvitations::class);
    $id = $invitations->issue($this->restaurant, $this->owner, $this->employee->email, $service->id, (string) Str::uuid());
    $offer = $invitations->review($this->restaurant, $this->employee, $id);
    $invitations->respond($this->restaurant, $this->employee, $id, $offer['revision'], true);
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$service->id]);

    $now = $now->addMinute();
    $this->post($terminate, $data)->assertSessionHasNoErrors();
    $review = $this->get($terminate)->inertiaProps('employee');
    $this->post($terminate, $review + ['confirmed' => true, 'password' => 'password', 'reason' => 'Last period'])->assertSessionHasNoErrors();
    $changes = DB::table('employment_changes')->orderBy('id')->get();
    expect($changes->pluck('retention_ends_at')->all())->toBe([
        '2029-02-28 23:59:00.123456', '2029-02-28 23:59:00.123456', '2029-03-01 00:00:00.123456',
    ])->and($changes->map(fn ($change) => json_decode($change->historical_role_ids))->all())
        ->toBe([[$admin->id, $service->id], [$admin->id, $service->id], [$service->id]]);

    $directory = app(EmployeeAccessDirectory::class);
    $note = route('owner-note', [$this->restaurant, $member->id]);
    $now = CarbonImmutable::parse('2029-03-01 00:00:00.123455', 'UTC');
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseCount('employment_changes', 1);
    $this->assertDatabaseHas('role_assignments', ['membership_id' => $member->id, 'role_snapshot_id' => $service->id]);
    expect($directory->employees($this->restaurant, $this->owner))->toHaveCount(2);
    $this->get($note)->assertExactJson(['note' => 'Last period']);
    $now = $now->addMicrosecond();
    $this->get($note)->assertExactJson(['note' => null]);
    expect(array_column($directory->employees($this->restaurant, $this->owner), 'name'))->toBe([$this->owner->name]);
    $this->artisan('employees:prune')->assertSuccessful();
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('employment_changes');
    $this->assertDatabaseMissing('role_assignments', ['membership_id' => $member->id]);
    $this->assertDatabaseHas('team_members', ['id' => $member->id, 'created_at' => null, 'updated_at' => null]);
    expect(array_column($directory->employees($this->restaurant, $this->owner), 'name'))->toBe([$this->owner->name]);
    $id = $invitations->issue($this->restaurant, $this->owner, $this->employee->email, $admin->id, (string) Str::uuid());
    $offer = $invitations->review($this->restaurant, $this->employee, $id);
    $invitations->respond($this->restaurant, $this->employee, $id, $offer['revision'], true);
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$admin->id]);
    expect($directory->employees($this->restaurant, $this->owner))->toHaveCount(2);
});

it('rejects earlier assignment and delegation reviews when a rehired administrator has the same roles', function () {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $assign = route('assignments.edit', [$this->restaurant, $member->id]);
    $delegate = route('delegation.edit', [$this->restaurant, $member->id]);
    $terminate = route('termination.review', [$this->restaurant, $member->id]);
    $assignment = $this->dashboardAs($this->owner, $this->restaurant)->get($assign)->inertiaProps('revision');
    $delegation = $this->get($delegate)->inertiaProps('revision');
    $review = $this->get($terminate)->inertiaProps('employee');
    $this->post($terminate, $review + ['confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    $invitations = app(EmployeeInvitations::class);
    $id = $invitations->issue($this->restaurant, $this->owner, $this->employee->email, $admin->id, (string) Str::uuid());
    $offer = $invitations->review($this->restaurant, $this->employee, $id);
    $invitations->respond($this->restaurant, $this->employee, $id, $offer['revision'], true);

    $this->put("$assign/$service->id", ['revision' => $assignment])->assertSessionHasErrors('assignment');
    $this->put($delegate, ['revision' => $delegation, 'roles' => [$service->id]])->assertSessionHasErrors('roles');
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$admin->id]);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('binds termination to its own review and consumes the owner recovery code only for a valid confirmation', function () {
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $this->dashboardAs($this->owner, $this->restaurant);
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['one-use']))])->save();
    $url = route('termination.review', [$this->restaurant, $member->id]);
    $review = $this->get($url)->assertInertia(fn ($page) => $page->where('requiresMfa', true))->inertiaProps('employee');
    $proof = ['confirmed' => true, 'password' => 'password', 'recovery_code' => 'one-use'];
    $deactivate = $this->get(route('deactivation.review', [$this->restaurant, $member->id]))->inertiaProps('employee');
    $this->post($url, $deactivate + $proof)->assertSessionHasErrors('employment');
    $this->post($url, $review + ['confirmed' => true, 'password' => 'password'])->assertSessionHasErrors('password');
    $this->post($url, $review + ['recovery_code' => 'wrong'] + $proof)->assertSessionHasErrors('password');
    $member->update(['status' => EmploymentStatus::Inactive]);
    $this->post($url, $review + $proof)->assertSessionHasErrors('employment');
    expect($this->owner->refresh()->recoveryCodes())->toBe(['one-use']);
    $fresh = $this->get($url)->inertiaProps('employee');
    $this->post($url, $fresh + $proof)->assertSessionHasNoErrors();
    expect($member->refresh()->status)->toBe(EmploymentStatus::Terminated)
        ->and($this->owner->refresh()->recoveryCodes())->not->toContain('one-use');
});

it('counts failed termination confirmations when the rate limiter uses the application database', function () {
    RateLimiter::swap(new CacheRateLimiter(Cache::store('database')));
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $url = route('termination.review', [$this->restaurant, $member->id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('employee') + ['confirmed' => true];

    for ($i = 0; $i < 5; $i++) {
        $this->post($url, $review + ['password' => 'incorrect'])->assertSessionHasErrors('password');
    }
    $this->post($url, $review + ['password' => 'password'])->assertSessionHasErrors(['password' => 'Too many attempts. Try again in a minute.']);
    expect($member->refresh()->status)->toBe(EmploymentStatus::Active);
    $this->assertDatabaseEmpty('employment_changes');
});

it('rolls back termination and recovery code consumption at the exact five-minute deadline', function () {
    $now = app(DatabaseClock::class)->now();
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(function () use (&$now) {
        return $now;
    });
    $this->app->instance(DatabaseClock::class, $clock);
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $this->dashboardAs($this->owner, $this->restaurant);
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['one-use']))])->save();
    $url = route('termination.review', [$this->restaurant, $member->id]);
    $review = $this->get($url)->inertiaProps('employee');
    Membership::updated(function () use (&$now) {
        $now = $now->addMinutes(5);
    });
    $this->post($url, $review + ['confirmed' => true, 'password' => 'password', 'recovery_code' => 'one-use'])->assertForbidden();
    expect($member->refresh()->status)->toBe(EmploymentStatus::Active)
        ->and($this->owner->refresh()->recoveryCodes())->toBe(['one-use']);
    $this->assertDatabaseCount('employment_changes', 0);
});

test('restaurant creation establishes independent ownership and one active owner employment without an invitation', function () {
    expect($this->restaurant->owner_id)->toBe($this->owner->id)
        ->and($this->restaurant->memberships()->where('user_id', $this->owner->id)->count())->toBe(1)
        ->and($this->permissions->activeEmployment($this->restaurant, $this->owner)->status)->toBe(EmploymentStatus::Active);
    $this->assertDatabaseCount('employee_invitations', 0);
    $this->assertDatabaseCount('role_assignments', 0);

    expect($this->permissions->has($this->restaurant, $this->owner, Permission::AccessDashboard))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeFalse();
});

it('counts the owner as an administrator only when their employment is active', function (string $status, bool $qualified) {
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->delete();
    $employment = $this->restaurant->memberships()->where('user_id', $this->owner->id);
    if ($status === 'absent') {
        $employment->delete();
    } else {
        $employment->update(['status' => $status]);
    }

    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBe($qualified);
    $this->assertDatabaseCount('role_assignments', 0);
})->with([['active', true], ['inactive', false], ['terminated', false], ['absent', false]]);

it('keeps existing Service access when administrative staffing is missing even if another restaurant has an owner', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive]);
    app(CreateTeam::class)->handle($this->owner, 'Other restaurant');

    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeFalse();
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeTrue();
});

it('counts an employee as an administrator only when they are active and have Dashboard access and personnel-management permission', function (Template $template, string $status, bool $qualified) {
    $role = ($this->createRole)($template, $template === Template::EmployeeAdministrator ? Scope::Restaurant : Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]);
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => $status]);

    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBe($qualified)
        ->and($this->north->fresh()->is_active)->toBeTruthy()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))
        ->toBe($template === Template::ServiceAccess);
    $this->assertDatabaseCount('role_assignments', 1);
    $this->assertDatabaseCount('role_delegations', 0);
})->with([
    [Template::EmployeeAdministrator, 'active', true],
    [Template::EmployeeAdministrator, 'inactive', false],
    [Template::EmployeeAdministrator, 'terminated', false],
    [Template::ServiceAccess, 'active', false],
    [Template::TerminalAdministrator, 'active', false],
]);

it('counts an employee with personnel-management permission only when Dashboard access is also granted', function (Permission $action) {
    // Analytical subset only; MVP templates cannot create these partial definitions.
    $personnel = RoleSnapshot::create([
        'restaurant_id' => $this->restaurant->id, 'name' => 'Analytical personnel fixture',
        'template' => Template::EmployeeAdministrator,
        'grants' => [$action->value => ['scope' => 'restaurant', 'branch_ids' => []]],
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    $dashboard = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $personnel);
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]);
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeFalse();

    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Active->value]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $dashboard);
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]);
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeTrue();
    $this->assertDatabaseCount('role_delegations', 0);
})->with([Permission::InviteEmployees, Permission::AdministerInvitations, Permission::AssignRoles, Permission::RemoveRoles]);

it('does not count an employee as an administrator when they only have viewing permissions', function () {
    // Analytical read-only fixture, not an additional product template.
    $readOnly = RoleSnapshot::create([
        'restaurant_id' => $this->restaurant->id, 'name' => 'Employee administrator',
        'template' => Template::EmployeeAdministrator,
        'grants' => [
            'dashboard:access' => ['scope' => 'restaurant', 'branch_ids' => []],
            'employees:view' => ['scope' => 'restaurant', 'branch_ids' => []],
            'roles:view' => ['scope' => 'restaurant', 'branch_ids' => []],
            'invitations:view' => ['scope' => 'restaurant', 'branch_ids' => []],
        ],
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $readOnly);
    $other = app(CreateTeam::class)->handle($this->employee, 'Other restaurant');
    $this->employee->switchTeam($other);
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    app(EmployeeInvitations::class)->issue($this->restaurant, $this->owner, 'pending@example.test', $admin->id, (string) Str::uuid());
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]);

    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeFalse()
        ->and($this->permissions->hasAdministrativeEmployee($other))->toBeTrue()
        ->and($this->north->fresh()->is_active)->toBeTruthy();
    $this->assertDatabaseCount('employee_invitations', 1);
});

it('uses current ownership when checking whether the owner is an active administrator', function () {
    // Ownership transfer remains outside the product; replace the authoritative fixture only.
    DB::table('teams')->where('id', $this->restaurant->id)->update(['owner_id' => $this->employee->id]);
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => EmploymentStatus::Inactive->value]);
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeFalse();
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => EmploymentStatus::Active->value]);
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeTrue();
});

it('reports no administrative employee when the restaurant is personal, deleted or nonexistent', function (string $context) {
    if ($context === 'personal') {
        DB::table('teams')->where('id', $this->restaurant->id)->update(['is_personal' => true]);
    } elseif ($context === 'deleted') {
        $this->restaurant->delete();
    } else {
        $this->restaurant->id = Team::max('id') + 1;
    }
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeFalse();
})->with(['personal', 'deleted', 'nonexistent']);

it('still counts the active owner when the last other administrator role is removed', function () {
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeTrue();
    $this->assertDatabaseEmpty('branch_readiness_notices');
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]);
    expect($this->permissions->hasAdministrativeEmployee($this->restaurant))->toBeFalse()
        ->and($this->north->fresh()->is_active)->toBeTruthy()
        ->and($this->south->fresh()->is_active)->toBeTruthy();
    $this->assertDatabaseCount('role_assignments', 0);
});

it('finds Service access for PIN preparation when the covered branch is not active', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->north->update(['is_active' => false]);

    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeFalse()
        ->and($this->north->fresh()->is_active)->toBeFalsy()
        ->and($role->fresh()->grants)->toBe($role->grants);
    $this->assertDatabaseCount('role_assignments', 1);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('finds Service access for PIN preparation through an all-branches role only when a non-closed branch exists', function () {
    $this->restaurant->branches()->update(['closed_at' => now(), 'is_active' => false]);
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse();

    $future = $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future', 'is_active' => false]);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeTrue();
    DB::table('branches')->where('id', $future->id)->update(['closed_at' => now()]);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse()
        ->and($role->fresh()->grants)->toBe(['service:access' => ['scope' => 'all_branches', 'branch_ids' => []]]);
});

it('does not find Service access for PIN preparation through terminal permissions on another branch', function () {
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $terminal = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $terminal);
    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse();

    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $south);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeTrue();
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $south);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse()
        ->and($north->fresh()->grants['service:access']['branch_ids'])->toBe([$this->north->id]);
});

it('finds Service access for PIN preparation when at least one covered branch is not closed', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    $this->south->update(['is_active' => false]);

    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeTrue()
        ->and($role->fresh()->grants['service:access']['branch_ids'])->toBe([$this->north->id, $this->south->id]);
});

it('does not find Service access for PIN preparation when employment is inactive or terminated', function (EmploymentStatus $status) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => $status->value]);

    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse();
    $this->assertDatabaseCount('role_assignments', 1);
})->with([EmploymentStatus::Inactive, EmploymentStatus::Terminated]);

it('does not find available Service access or PIN preparation access without a Service permission', function (?Template $template) {
    if ($template !== null) {
        $role = ($this->createRole)($template, $template === Template::EmployeeAdministrator ? Scope::Restaurant : Scope::AllBranches);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    }
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeFalse();
})->with([null, Template::TerminalAdministrator, Template::EmployeeAdministrator]);

it('does not find available Service access or PIN preparation access after withdrawal despite stale models', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeTrue();
    DB::table('teams')->where('id', $this->restaurant->id)->update(['withdrawn_at' => now()]);

    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse()
        ->and($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->owner))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->owner, $this->south))->toBeFalse()
        ->and($this->north->fresh()->is_active)->toBeTruthy();
    $this->assertDatabaseCount('role_assignments', 1);
});

it('does not borrow Service access for PIN preparation from the preferred restaurant', function () {
    $other = app(CreateTeam::class)->handle($this->employee, 'Other restaurant');
    $other->branches()->create(['name' => 'Other branch', 'slug' => 'other', 'is_active' => false]);
    $this->employee->switchTeam($other);

    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->employee))->toBeFalse()
        ->and($this->permissions->hasServiceAccessForPinPreparation($other, $this->employee))->toBeTrue()
        ->and($this->permissions->hasServiceAccessForPinPreparation($other, $this->owner))->toBeFalse();
});

it('does not find available Service access or PIN preparation access in personal, deleted or nonexistent restaurants', function (string $context) {
    if ($context === 'personal') {
        DB::table('teams')->where('id', $this->restaurant->id)->update(['is_personal' => true]);
    } elseif ($context === 'deleted') {
        $this->restaurant->delete();
    } else {
        $this->restaurant->id = Team::max('id') + 1;
    }
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->owner))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->owner, $this->north))->toBeFalse();
})->with(['personal', 'deleted', 'nonexistent']);

it('finds Service access for owner PIN preparation only when a non-closed branch exists', function () {
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->owner))->toBeTrue();
    DB::table('branches')->where('restaurant_id', $this->restaurant->id)->update(['closed_at' => now()]);
    expect($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $this->owner))->toBeFalse();
    $this->assertDatabaseCount('role_assignments', 0);
});

it('finds available Service access only at currently active non-closed branches without changing grants or PIN preparation', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeTrue();

    // Keep the supplied branch model stale while the persisted availability changes.
    DB::table('branches')->where('id', $this->north->id)->update(['is_active' => false]);
    foreach ([$this->employee, $this->owner] as $actor) {
        expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $actor, $this->north))->toBeFalse()
            ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $actor, $this->south))->toBeTrue()
            ->and($this->permissions->has($this->restaurant, $actor, Permission::AccessService, $this->north))->toBeTrue()
            ->and($this->permissions->hasServiceAccessForPinPreparation($this->restaurant, $actor))->toBeTrue();
    }
    DB::table('branches')->where('id', $this->north->id)->update(['is_active' => true]);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeTrue();
    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    foreach ([$this->employee, $this->owner] as $actor) {
        expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $actor, $this->north))->toBeFalse()
            ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $actor, $this->south))->toBeTrue();
    }
    expect($role->fresh()->grants)->toBe($role->grants);
    $this->assertDatabaseCount('role_assignments', 1);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('requires a current Service grant for the requested available branch rather than another permission or branch', function () {
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $terminal = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $terminal);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->south))->toBeFalse();
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $south);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $north);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->south))->toBeTrue();
});

it('requires current active employment for available Service access even for the owner', function (string $status) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->restaurant->memberships()->update(['status' => $status]);
    foreach ([$this->employee, $this->owner] as $actor) {
        expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $actor, $this->north))->toBe($status === 'active');
    }
})->with(['active', 'inactive', 'terminated']);

it('does not find available Service access for an owner without an employment relationship', function () {
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->delete();
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->owner, $this->north))->toBeFalse();
});

it('finds available Service access at future branches only when scope covers them and they become active', function () {
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $named = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $namedEmployee = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $all);
    $this->roles->assign($this->restaurant, $this->owner, $namedEmployee, $named);
    $future = $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future', 'is_active' => false]);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $future))->toBeFalse();
    DB::table('branches')->where('id', $future->id)->update(['is_active' => true]);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $future))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->owner, $future))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $namedEmployee, $future))->toBeFalse();
    $this->assertDatabaseCount('role_assignments', 2);
});

it('keeps available Service access in the explicit restaurant and rejects foreign or missing branches', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $other = app(CreateTeam::class)->handle($this->employee, 'Other restaurant');
    $foreign = $other->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $this->employee->switchTeam($other);
    expect($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->north))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->employee, $this->south))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($other, $this->employee, $foreign))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->owner, $foreign))->toBeFalse()
        ->and($this->permissions->hasAvailableServiceAccess($other, $this->owner, $foreign))->toBeFalse();
    $missing = clone $foreign;
    $missing->id++;
    expect($this->permissions->hasAvailableServiceAccess($other, $this->employee, $missing))->toBeFalse();
});

test('service north and terminal south compose without exchanging permissions or scopes', function () {
    $service = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $terminals = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $service);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->south))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::ViewTerminals, $this->north))->toBeFalse();

    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $terminals);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeTrue();
    foreach ([Permission::ViewTerminals, Permission::AuthorizeTerminals, Permission::RevokeTerminals] as $permission) {
        expect($this->permissions->has($this->restaurant, $this->employee, $permission, $this->south))->toBeTrue()
            ->and($this->permissions->has($this->restaurant, $this->employee, $permission, $this->north))->toBeFalse();
    }

    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $terminals);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeTrue();
});

test('additive removal retains only overlapping permission scopes and leaves snapshots listed', function () {
    $both = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $both);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $south);
    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $both))->toBeTrue();
    $this->assertDatabaseCount('role_assignments', 2);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $both);

    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->south))->toBeTrue()
        ->and(RoleSnapshot::count())->toBe(2)
        ->and($both->fresh()->grants['service:access']['branch_ids'])->toBe([$this->north->id, $this->south->id]);
});

test('only all-branches scopes and protected owner entry expand to future branches', function () {
    $named = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $other = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $named);
    $this->roles->assign($this->restaurant, $this->owner, $other, $all);
    $future = $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future']);

    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $future))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $other, Permission::AccessService, $future))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->owner, Permission::AccessService, $future))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $other, Permission::ViewTerminals, $future))->toBeFalse();
});

test('terminal and personnel templates preserve their exact approved allocations', function () {
    $terminal = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    expect($terminal->grants)->toBe([
        'dashboard:access' => ['scope' => 'restaurant', 'branch_ids' => []],
        'terminals:view' => ['scope' => 'named_branches', 'branch_ids' => [$this->south->id]],
        'terminals:authorize' => ['scope' => 'named_branches', 'branch_ids' => [$this->south->id]],
        'terminals:revoke' => ['scope' => 'named_branches', 'branch_ids' => [$this->south->id]],
    ]);
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    expect(array_keys($personnel->grants))->toBe([
        'dashboard:access', 'roles:view', 'employees:view', 'employees:invite',
        'invitations:view', 'invitations:administer', 'roles:assign', 'roles:remove',
    ]);
    foreach ($personnel->grants as $grant) {
        expect($grant)->toBe(['scope' => 'restaurant', 'branch_ids' => []]);
    }
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);
});

test('creation retries return one result while deliberate duplicate definitions remain distinct', function () {
    $definition = new RoleDefinition($this->restaurant->id, '  North  ', Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $attempt = (string) Str::uuid();
    $first = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), $attempt);
    $retry = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), $attempt);
    expect($retry->id)->toBe($first->id)->and($first->name)->toBe('North');
    $second = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    expect($second->id)->not->toBe($first->id)
        ->and($this->roles->matchingSnapshots($this->restaurant, $this->owner, $definition)->modelKeys())->toBe([$first->id, $second->id]);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('checks the role creation policy for the explicit actor on reviews, duplicate lookups and retries', function () {
    $this->actingAs($this->employee);
    $review = fn () => $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches);
    $definition = $review()['definition'];
    $attempt = (string) Str::uuid();
    $create = fn () => $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), $attempt);
    $matches = fn () => $this->roles->matchingSnapshots($this->restaurant, $this->owner, $definition);
    $role = $create();
    expect($matches()->modelKeys())->toBe([$role->id]);

    Gate::before(fn (User $user, string $ability) => $ability === 'createRole' ? false : null);

    expect($review)->toThrow(AuthorizationException::class)
        ->and($matches)->toThrow(AuthorizationException::class)
        ->and($create)->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('role_snapshots', 1);
});

test('changing only the reviewed name template or scope rejects creation', function (string $field) {
    $reviewed = new RoleDefinition($this->restaurant->id, 'North', Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    $changed = new RoleDefinition(
        $this->restaurant->id, $field === 'name' ? 'Renamed' : 'North',
        $field === 'template' ? Template::TerminalAdministrator : Template::ServiceAccess,
        $field === 'mode' ? Scope::AllBranches : Scope::NamedBranches,
        $field === 'mode' ? [] : ($field === 'branches' ? [$this->north->id] : [$this->north->id, $this->south->id]),
    );
    expect(fn () => $this->roles->create($this->restaurant, $this->owner, $changed, $reviewed->revision(), (string) Str::uuid()))->toThrow(DomainException::class);
    $this->assertDatabaseCount('role_snapshots', 0);
})->with(['name', 'template', 'mode', 'branches']);

test('role names reject blank multiline markup and over-limit input', function (string $name) {
    expect(fn () => new RoleDefinition($this->restaurant->id, $name, Template::ServiceAccess, Scope::AllBranches))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches, [], $name))->toThrow(InvalidArgumentException::class);
})->with(['', ' ', "Line\nBreak", '<b>Owner</b>', str_repeat('a', 101)]);

test('a 100-character name is valid and names never grant protected authority', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches, [], str_repeat('a', 100));
    expect(mb_strlen($role->name))->toBe(100);
    $ownerNamed = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches, [], 'Owner');
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $ownerNamed);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeFalse();
});

test('branch templates require explicit valid scope and personnel scope cannot be edited', function (Template $template, Scope $scope, array $ids) {
    expect(fn () => new RoleDefinition($this->restaurant->id, 'Invalid', $template, $scope, $ids))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->roles->reviewCreation($this->restaurant, $this->owner, $template, $scope, $ids))->toThrow(InvalidArgumentException::class);
})->with([
    [Template::ServiceAccess, Scope::NamedBranches, []],
    [Template::TerminalAdministrator, Scope::Restaurant, []],
    [Template::ServiceAccess, Scope::AllBranches, [1]],
    [Template::EmployeeAdministrator, Scope::NamedBranches, [1]],
    [Template::EmployeeAdministrator, Scope::Restaurant, [1]],
]);

test('foreign or closed branches reject the entire named definition', function (string $case) {
    $branch = $case === 'foreign'
        ? Team::factory()->create()->branches()->create(['name' => 'Foreign', 'slug' => 'foreign'])
        : $this->south;
    if ($case === 'closed') {
        DB::table('branches')->where('id', $branch->id)->update(['closed_at' => now()]);
    }
    $definition = new RoleDefinition($this->restaurant->id, 'Mixed', Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $branch->id]);
    expect(fn () => $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid()))->toThrow(DomainException::class)
        ->and(fn () => $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $branch->id]))->toThrow(DomainException::class);
    $this->assertDatabaseCount('role_snapshots', 0);
})->with(['foreign', 'closed']);

test('snapshots reject editing renaming and deletion after creation', function (string $operation) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    expect(fn () => $operation === 'delete' ? $role->delete() : $role->update(['name' => 'Changed']))->toThrow(LogicException::class);
    expect($role->fresh()->name)->toBe('Role');
})->with(['rename', 'delete']);

it('hides assignment links and denies all editor routes before target lookup when the view policy denies access', function () {
    $team = $this->restaurant;
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($team, $this->owner, $this->employee, $admin);
    $id = $this->permissions->activeEmployment($team, $this->employee)->id;
    Gate::before(fn (User $user, string $ability) => $ability === 'viewRoleAssignments' ? false : null);

    $this->dashboardAs($this->owner, $team)->get(route('employees', $team))->assertOk()->assertInertia(fn ($page) => $page
        ->where('assignmentTargets', [])->where('delegationTargets', [$id])->where('dashboard.roles', true));
    $url = route('assignments.edit', [$team, 0]);
    $this->get($url)->assertForbidden();
    $this->put("$url/$admin->id")->assertForbidden();
    $this->delete("$url/$admin->id")->assertForbidden();
});

it('requires the assignment view policy for reviews and confirmations but keeps role actions independent', function () {
    $this->actingAs($this->employee);
    $team = $this->restaurant;
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $id = $this->permissions->activeEmployment($team, $this->employee)->id;
    $review = fn () => $this->roles->reviewAssignments($team, $this->owner, $id);
    $revision = $review()['revision'];
    Gate::before(fn (User $user, string $ability) => $ability === 'viewRoleAssignments' ? false : null);

    expect($review)->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->confirmAssignment($team, $this->owner, $id, $role->id, true, $revision))->toThrow(AuthorizationException::class)
        ->and($this->roles->assignmentChoices($team, $this->owner, $this->employee))->toBe(['assignable' => [$role->id], 'removable' => []]);
    $this->roles->assign($team, $this->owner, $this->employee, $role);
    expect($this->roles->removalRetainsAccess($team, $this->owner, $this->employee, $role))->toBeFalse();
    $this->roles->remove($team, $this->owner, $this->employee, $role);
    $this->assertDatabaseEmpty('role_assignments');
});

it('rechecks the :dataset policy for the delegated actor on role choices, previews and writes', function (string $denied) {
    $this->actingAs($this->owner);
    $team = $this->restaurant;
    $actor = employeeAt($team);
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $assigned = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $available = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($team, $this->owner, $actor, $admin);
    $this->roles->assign($team, $this->owner, $this->employee, $assigned);
    $list = $this->roles->delegationList($team, $this->owner, $actor);
    $this->roles->setDelegationList($team, $this->owner, $actor, [$assigned->id, $available->id], $list['revision']);
    $id = $this->permissions->activeEmployment($team, $this->employee)->id;
    $review = fn () => $this->roles->reviewAssignments($team, $actor, $id);
    $revision = $review()['revision'];
    Gate::before(fn (User $user, string $ability) => $user->is($actor) && $ability === $denied ? false : null);

    $choices = $this->roles->assignmentChoices($team, $actor, $this->employee);
    $rows = $review()['roles'];
    if ($denied === 'assignRole') {
        expect($choices)->toBe(['assignable' => [], 'removable' => [$assigned->id]])
            ->and(array_column($rows, 'id'))->toBe([$assigned->id])->and($rows[0]['removable'])->toBeTrue()
            ->and(fn () => $this->roles->assign($team, $actor, $this->employee, $available))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->roles->confirmAssignment($team, $actor, $id, $available->id, true, $revision))->toThrow(AuthorizationException::class);
    } else {
        expect($choices)->toBe(['assignable' => [$available->id], 'removable' => []])
            ->and(array_column($rows, 'id'))->toBe([$assigned->id, $available->id])->and($rows[0]['removable'])->toBeFalse()
            ->and(fn () => $this->roles->removalRetainsAccess($team, $actor, $this->employee, $assigned))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->roles->remove($team, $actor, $this->employee, $assigned))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->roles->confirmAssignment($team, $actor, $id, $assigned->id, false, $revision))->toThrow(AuthorizationException::class);
    }
    expect($this->permissions->roles($team, $this->employee)->modelKeys())->toBe([$assigned->id]);
})->with(['assignRole', 'removeRole']);

it('scopes both the employee and the role to the restaurant before checking the assignment review', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $foreign = $other->memberships()->create(['user_id' => $this->employee->id])->refresh();
    $definition = new RoleDefinition($other->id, 'Service', Template::ServiceAccess, Scope::AllBranches);
    $otherRole = $this->roles->create($other, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $local = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $url = route('assignments.edit', [$this->restaurant, $local->id]);
    $wrongEmployee = route('assignments.edit', [$this->restaurant, $foreign->id]);

    foreach (['assignRole', 'removeRole'] as $ability) {
        expect($this->owner->can($ability, [$this->restaurant, $local, $role]))->toBeTrue()
            ->and($this->owner->can($ability, [$this->restaurant, $foreign, $role]))->toBeFalse()
            ->and($this->owner->can($ability, [$this->restaurant, $local, $otherRole]))->toBeFalse();
    }
    $this->dashboardAs($this->owner, $this->restaurant)->get($wrongEmployee)->assertNotFound();
    $this->put("$wrongEmployee/$role->id")->assertNotFound();
    $this->delete("$url/$otherRole->id")->assertNotFound();
    $this->put("$url/$role->id", ['revision' => ['invalid']])->assertRedirect($url)
        ->assertSessionHasErrors(['assignment' => 'Roles or branches changed. Review the updated access before trying again.']);
    $this->assertDatabaseEmpty('role_assignments');
});

it('returns to the directory without changing historical roles when employment ends after review', function (EmploymentStatus $status) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $member = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    $url = route('assignments.edit', [$this->restaurant, $member->id]);
    $directory = route('employees', $this->restaurant);
    $revision = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('revision');
    $member->update(['status' => $status]);

    expect($this->owner->can('assignRole', [$this->restaurant, $member, $role]))->toBeFalse()
        ->and($this->owner->can('removeRole', [$this->restaurant, $member, $role]))->toBeFalse();
    $this->get($url)->assertRedirect($directory);
    $this->get($directory)->assertInertia(fn ($page) => $page
        ->where('assignmentTargets', [$this->permissions->activeEmployment($this->restaurant, $this->owner)->id]));
    $this->delete("$url/$role->id", compact('revision'))->assertRedirect($directory)
        ->assertSessionHasErrors(['assignment' => 'This employee is no longer active. No changes were saved.']);
    $this->assertDatabaseHas('role_assignments', ['membership_id' => $member->id, 'role_snapshot_id' => $role->id]);
})->with([EmploymentStatus::Inactive, EmploymentStatus::Terminated]);

it('requires Dashboard, employee and role visibility to review or confirm a delegated assignment outside HTTP', function (Permission $missing) {
    $this->actingAs($this->owner);
    $team = $this->restaurant;
    $actor = employeeAt($team);
    // Analytical grants isolate each read permission from assignment authority.
    $permissions = array_diff(['dashboard:access', 'employees:view', 'roles:view', 'roles:assign'], [$missing->value]);
    $admin = RoleSnapshot::create([
        'restaurant_id' => $team->id, 'name' => 'Analytical editor', 'template' => Template::EmployeeAdministrator,
        'grants' => array_fill_keys($permissions, ['scope' => 'restaurant', 'branch_ids' => []]),
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($team, $this->owner, $actor, $admin);
    $this->roles->setDelegationList($team, $this->owner, $actor, [$role->id], $this->roles->delegationList($team, $this->owner, $actor)['revision']);
    $id = $this->permissions->activeEmployment($team, $this->employee)->id;
    $revision = $this->roles->reviewAssignments($team, $this->owner, $id)['revision'];

    expect(fn () => $this->roles->reviewAssignments($team, $actor, $id))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->confirmAssignment($team, $actor, $id, $role->id, true, $revision))->toThrow(AuthorizationException::class)
        ->and($this->permissions->roles($team, $this->employee))->toBeEmpty();
})->with([Permission::AccessDashboard, Permission::ViewEmployees, Permission::ViewRoles]);

it('does not replay an interrupted Service assignment or removal after a later reversal', function (bool $assign) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $url = route('assignments.edit', [$this->restaurant, $id]);
    if (! $assign) {
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    }
    $review = ['revision' => $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('revision')];
    $retry = fn () => $assign ? $this->put("$url/$role->id", $review) : $this->delete("$url/$role->id", $review);
    $retry()->assertSessionHasNoErrors();
    if ($assign) {
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    } else {
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    }
    $retry()->assertSessionHasErrors('assignment');
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe($assign ? [] : [$role->id]);
})->with([true, false]);

it('rejects a stale removal when another role no longer covers the employee’s branch', function () {
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $url = route('assignments.edit', [$this->restaurant, $id]);
    $page = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn ($page) => $page->component('assignments')->missing('auth')->missing('employee.email')
            ->where('roles.0.retainsAccess', false)->where('roles.0.grants.service:access.branches.0.name', 'North')
            ->where('roles.1.grants.service:access.scope', 'all_branches'));
    $this->put("$url/$all->id", ['revision' => $page->inertiaProps('revision')])->assertRedirect($url)->assertSessionHasNoErrors();
    $data = ['revision' => $this->get($url)->assertInertia(fn ($page) => $page->where('roles.0.retainsAccess', true)
        ->where('roles.1.retainsAccess', true))->inertiaProps('revision')];
    $this->delete("$url/$all->id", $data)->assertRedirect($url)->assertSessionHasNoErrors();
    $this->delete("$url/$north->id", $data)->assertSessionHasErrors('assignment');
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$north->id]);
});

it('limits Dashboard role changes to the administrator’s current delegation and ordinary employees', function () {
    $admin = employeeAt($this->restaurant);
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $admin, $personnel);
    $this->roles->assign($this->restaurant, $this->owner, employeeAt($this->restaurant), $personnel);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [$service->id], $this->roles->delegationList($this->restaurant, $this->owner, $admin)['revision']);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $url = route('assignments.edit', [$this->restaurant, $id]);
    $this->dashboardAs($admin, $this->restaurant)->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page
        ->where('assignmentTargets', [$id])->where('canManageEmployment', false)->where('canInvite', true)
        ->where('ownerMembership', $this->permissions->activeEmployment($this->restaurant, $this->owner)->id));
    $data = ['revision' => $this->get($url)->assertInertia(fn ($page) => $page->has('roles', 1)->where('roles.0.id', $service->id))->inertiaProps('revision')];
    $this->put("$url/$personnel->id", $data)->assertForbidden();
    $this->put("$url/$service->id", $data)->assertRedirect($url)->assertSessionHasNoErrors();
    $data = ['revision' => $this->get($url)->assertInertia(fn ($page) => $page->where('roles.0.removable', true))->inertiaProps('revision')];
    $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [], $this->roles->delegationList($this->restaurant, $this->owner, $admin)['revision']);
    $this->delete("$url/$service->id", $data)->assertForbidden();
    $this->get($url)->assertInertia(fn ($page) => $page->where('roles.0.removable', false));
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$service->id]);
});

it('allows only session-bound removal of existing roles after withdrawal', function () {
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->owner, $service);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->owner)->id;
    $url = route('assignments.edit', [$this->restaurant, $id]);
    $this->restaurant->update(['withdrawn_at' => now()]);
    $page = $this->dashboardAs($this->owner, $this->restaurant)->get($url);
    $this->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page
        ->where('ownerMembership', $id)->where('canManageEmployment', true)->where('canInvite', false)->where('dashboard.invitations', true));
    $data = ['revision' => $page->inertiaProps('revision')];
    $this->dashboardAs($this->owner, $this->restaurant)->withHeader('X-Dashboard-Context', $page->inertiaProps('dashboard.binding'))->delete("$url/$service->id", $data)->assertForbidden();
    $this->assertDatabaseCount('role_assignments', 1);
    $this->dashboardAs($this->owner, $this->restaurant)->delete("$url/$service->id", $data)->assertRedirect($url)->assertSessionHasNoErrors();
    $revision = $this->get($url)->assertInertia(fn ($page) => $page->where('roles', []))->inertiaProps('revision');
    $this->put("$url/$service->id", ['revision' => $revision])->assertForbidden();
    $this->assertDatabaseCount('role_assignments', 0);
    expect($this->restaurant->fresh()->owner_id)->toBe($this->owner->id);
});

it('hides delegation links and denies requests before target lookup or validation when the policy denies the owner', function () {
    Gate::before(fn (User $user, string $ability) => $ability === 'manageRoleDelegation' ? false : null);

    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $this->dashboardAs($this->owner, $this->restaurant)->get(route('employees', $this->restaurant))->assertOk()
        ->assertInertia(fn ($page) => $page->where('delegationTargets', [])->has('assignmentTargets', 2)->where('canManageEmployment', true));
    $this->get(route('delegation.edit', [$this->restaurant, 0]))->assertForbidden();
    $this->put(route('delegation.update', [$this->restaurant, $id]), [])->assertForbidden();
    $this->assertDatabaseEmpty('role_delegations');
});

it('lets the owner save and clear one administrator’s list without granting Service access', function () {
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $other = employeeAt($this->restaurant);
    foreach ([$this->employee, $other, $this->owner] as $admin) {
        $this->roles->assign($this->restaurant, $this->owner, $admin, $personnel);
    }
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $otherId = $this->permissions->activeEmployment($this->restaurant, $other)->id;
    $this->dashboardAs($this->owner, $this->restaurant);
    $this->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page->where('delegationTargets', [$id, $otherId]));
    $url = route('delegation.edit', [$this->restaurant, $id]);
    $revision = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee($this->employee->email)->assertInertia(fn ($page) => $page->component('delegation')->missing('auth')->missing('teams')
        ->where('administrator.membership_id', $id)->missing('administrator.email')->where('selected', [])->has('roles', 2)
        ->where('roles.0.grants.service:access.branches.0.name', 'North')->where('roles.1.grants.service:access.scope', 'all_branches'))
        ->inertiaProps('revision');
    $this->put($url, ['revision' => $revision, 'roles' => [$north->id]])->assertRedirect($url)->assertSessionHasNoErrors();
    $offer = app(EmployeeInvitations::class)->issue($this->restaurant, $this->employee, 'new@example.test', $north->id, (string) Str::uuid());
    $this->put($url, ['revision' => $revision, 'roles' => [$all->id]])->assertRedirect($url)
        ->assertSessionHasErrors(['roles' => 'The delegation list changed. Review it again.']);
    $this->assertDatabaseHas('employee_invitations', ['id' => $offer, 'status' => 'pending']);
    $current = $this->get($url)->assertInertia(fn ($page) => $page->where('selected', [$north->id]))->inertiaProps('revision');
    expect($this->permissions->canDelegate($this->restaurant, $this->employee, $north, Permission::InviteEmployees))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse()
        ->and($this->roles->delegationList($this->restaurant, $this->owner, $other)['roles'])->toBe([]);
    $this->put($url, ['revision' => $current, 'roles' => []])->assertRedirect($url)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('employee_invitations', ['id' => $offer, 'status' => 'cancelled']);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('shows an existing protected delegation reference only so the owner can remove it', function () {
    $team = $this->restaurant;
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($team, $this->owner, $this->employee, $personnel);
    $list = $this->roles->delegationList($team, $this->owner, $this->employee);
    $this->roles->setDelegationList($team, $this->owner, $this->employee, [$service->id, $personnel->id], $list['revision']);
    $revision = $this->roles->delegationList($team, $this->owner, $this->employee)['revision'];
    $url = route('delegation.edit', [$team, $list['administrator']['membership_id']]);

    $this->dashboardAs($this->owner, $team)->get($url)->assertInertia(fn ($page) => $page
        ->where('revision', $revision)->where('selected', [$personnel->id, $service->id])->has('roles', 2)
        ->where('roles.0.id', $personnel->id)->where('roles.0.protected', true)->where('roles.0.removalOnly', false)
        ->where('roles.1.id', $service->id)->where('roles.1.protected', false));
    $this->put($url, ['revision' => $revision, 'roles' => [$personnel->id, $service->id]])->assertRedirect($url)
        ->assertSessionHasErrors(['roles' => 'Only the owner can grant employee administration.']);
    $this->put($url, ['revision' => $revision, 'roles' => [$service->id]])->assertRedirect($url)->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn ($page) => $page->where('selected', [$service->id])->has('roles', 1)->where('roles.0.id', $service->id));
});

it('scopes delegation to an existing account in the restaurant before validating the form', function (string $case) {
    $target = match ($case) {
        'foreign' => app(CreateTeam::class)->handle($this->owner, 'Other')->memberships()->create(['user_id' => $this->employee->id]),
        'deleted' => $this->restaurant->memberships()->create(['user_id' => null, 'status' => EmploymentStatus::Terminated]),
    };
    $url = route('delegation.edit', [$this->restaurant, $target->id]);
    $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertNotFound();
    $this->put($url)->assertNotFound();
})->with(['foreign', 'deleted']);

it('returns the owner to Employees without saving if the target loses administrator status during editing', function () {
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $personnel);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $url = route('delegation.edit', [$this->restaurant, $id]);
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertInertia(fn ($page) => $page->where('roles', []));
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $personnel);
    $this->get($url)->assertRedirectToRoute('employees', $this->restaurant);
    $this->put($url, ['revision' => $review->inertiaProps('revision'), 'roles' => [$personnel->id]])->assertRedirect($url)
        ->assertSessionHasErrors(['roles' => 'Only the owner can grant employee administration.']);
    $this->put($url, ['revision' => $review->inertiaProps('revision'), 'roles' => [$service->id]])
        ->assertRedirectToRoute('employees', $this->restaurant)
        ->assertSessionHasErrors(['delegation' => 'This employee is no longer eligible for a delegation list. No changes were saved.']);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('blocks direct delegation requests from administrators and rejects protected roles, foreign roles and stale forms', function () {
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $personnel);
    $id = $this->permissions->activeEmployment($this->restaurant, $this->employee)->id;
    $url = route('delegation.edit', [$this->restaurant, $id]);
    $this->dashboardAs($this->owner, $this->restaurant);
    $review = $this->get($url);
    $data = ['revision' => $review->inertiaProps('revision'), 'roles' => [$service->id]];
    $this->put($url, ['roles' => [$personnel->id]] + $data)->assertSessionHasErrors('roles');
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $definition = new RoleDefinition($other->id, 'Other', Template::EmployeeAdministrator, Scope::Restaurant);
    $foreign = $this->roles->create($other, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->put($url, ['roles' => [$service->id, $foreign->id]] + $data)->assertRedirect($url)
        ->assertSessionHasErrors(['roles' => 'Every delegated role must belong to this restaurant.']);
    $this->get($url)->assertInertia(fn ($page) => $page->where('selected', [])->where('revision', $data['revision']));
    $this->dashboardAs($this->owner, $this->restaurant)->withHeader('X-Dashboard-Context', $review->inertiaProps('dashboard.binding'))->put($url, $data)->assertForbidden();
    $this->dashboardAs($this->employee, $this->restaurant)->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page->where('delegationTargets', []));
    $this->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->missing('selected')->missing('roles')->missing('administrator'));
    $this->put($url, $data)->assertForbidden();
    $this->dashboardAs($this->owner, $this->restaurant);
    $this->restaurant->update(['withdrawn_at' => now()]);
    $this->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page->where('delegationTargets', [$id]));
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('dashboard.readOnly', true));
    $this->put($url, $data)->assertForbidden();
    $this->assertDatabaseCount('role_delegations', 0);
});

test('delegation starts empty stays personal and confers no operational grants', function () {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $adminA = employeeAt($this->restaurant);
    $adminB = employeeAt($this->restaurant);
    foreach ([$adminA, $adminB] as $admin) {
        $this->roles->assign($this->restaurant, $this->owner, $admin, $adminRole);
        expect($this->permissions->canDelegate($this->restaurant, $admin, $north, Permission::AssignRoles))->toBeFalse()
            ->and($this->roles->delegationList($this->restaurant, $this->owner, $admin)['roles'])->toBe([])
            ->and($this->roles->assignmentChoices($this->restaurant, $admin, $this->employee))->toBe(['assignable' => [], 'removable' => []]);
    }
    $emptyA = $this->roles->delegationList($this->restaurant, $this->owner, $adminA);
    expect(fn () => $this->roles->setDelegationList($this->restaurant, $this->owner, $adminB, [$south->id], $emptyA['revision']))->toThrow(DomainException::class);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $adminA, [$north->id], $emptyA['revision']);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $adminB, [$south->id], $this->roles->delegationList($this->restaurant, $this->owner, $adminB)['revision']);
    expect(array_column($this->roles->delegationList($this->restaurant, $this->owner, $adminA)['roles'], 'id'))->toBe([$north->id])
        ->and(array_column($this->roles->delegationList($this->restaurant, $this->owner, $adminB)['roles'], 'id'))->toBe([$south->id])
        ->and($this->roles->delegationList($this->restaurant, $this->owner, $adminA)['revision'])->not->toBe($emptyA['revision'])
        ->and($this->roles->assignmentChoices($this->restaurant, $adminA, $this->employee))->toBe(['assignable' => [$north->id], 'removable' => []])
        ->and($this->roles->assignmentChoices($this->restaurant, $adminB, $this->employee))->toBe(['assignable' => [$south->id], 'removable' => []]);

    foreach ([Permission::AssignRoles, Permission::RemoveRoles, Permission::InviteEmployees] as $action) {
        expect($this->permissions->canDelegate($this->restaurant, $adminA, $north, $action))->toBeTrue()
            ->and($this->permissions->canDelegate($this->restaurant, $adminA, $south, $action))->toBeFalse()
            ->and($this->permissions->canDelegate($this->restaurant, $adminB, $south, $action))->toBeTrue()
            ->and($this->permissions->canDelegate($this->restaurant, $adminB, $north, $action))->toBeFalse();
    }
    $this->roles->assign($this->restaurant, $adminA, $this->employee, $north);
    expect($this->permissions->has($this->restaurant, $adminA, Permission::AccessService, $this->north))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $adminA, Permission::ViewEmployees))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeTrue()
        ->and($this->roles->assignmentChoices($this->restaurant, $adminA, $this->employee))->toBe(['assignable' => [], 'removable' => [$north->id]])
        ->and($this->roles->assignmentChoices($this->restaurant, $adminB, $this->employee))->toBe(['assignable' => [$south->id], 'removable' => []]);
    expect(fn () => $this->roles->assign($this->restaurant, $adminA, $this->employee, $south))->toThrow(AuthorizationException::class);
    $this->roles->remove($this->restaurant, $adminA, $this->employee, $north);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse();
});

test('only owners may create snapshots or edit an administrators delegation list', function () {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $adminRole);
    $definition = new RoleDefinition($this->restaurant->id, 'New', Template::ServiceAccess, Scope::AllBranches);
    expect(fn () => $this->roles->create($this->restaurant, $this->employee, $definition, $definition->revision(), (string) Str::uuid()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->reviewCreation($this->restaurant, $this->employee, Template::ServiceAccess, Scope::AllBranches))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->setDelegationList($this->restaurant, $this->employee, $this->employee, [], 'stale'))->toThrow(AuthorizationException::class);
});

test('administrators cannot change their own roles another administrators roles or grant personnel powers', function (string $case) {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant, [], 'Unassuming name');
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $actor = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $actor, $adminRole);
    $this->roles->assign($this->restaurant, $this->owner, $actor, $service);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $actor, [$service->id, $adminRole->id], $this->roles->delegationList($this->restaurant, $this->owner, $actor)['revision']);
    $target = match ($case) {
        'self' => $actor,
        'owner' => $this->owner,
        default => $this->employee,
    };
    if ($case === 'other administrator') {
        $this->roles->assign($this->restaurant, $this->owner, $target, $adminRole);
    }
    $role = $case === 'promotion' ? $adminRole : $service;
    $this->roles->assign($this->restaurant, $this->owner, $target, $service);
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $target))->toBe([
        'assignable' => [], 'removable' => $case === 'promotion' ? [$service->id] : [],
    ]);
    expect(fn () => $this->roles->assign($this->restaurant, $actor, $target, $role))->toThrow(AuthorizationException::class);
    if ($case !== 'promotion') {
        expect(fn () => $this->roles->remove($this->restaurant, $actor, $target, $service))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->roles->removalRetainsAccess($this->restaurant, $actor, $target, $service))->toThrow(AuthorizationException::class);
    }
    expect($this->permissions->canDelegate($this->restaurant, $actor, $adminRole, Permission::InviteEmployees))->toBeFalse();
})->with(['self', 'other administrator', 'owner', 'promotion']);

test('the owner can manage ordinary own assignments without changing protected ownership', function () {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    expect($this->roles->assignmentChoices($this->restaurant, $this->owner, $this->owner))->toBe(['assignable' => [$adminRole->id], 'removable' => []]);
    $this->roles->assign($this->restaurant, $this->owner, $this->owner, $adminRole);
    expect($this->roles->assignmentChoices($this->restaurant, $this->owner, $this->owner))->toBe(['assignable' => [], 'removable' => [$adminRole->id]]);
    // Protected ownership is not access retained through another ordinary role.
    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->owner, $adminRole))->toBeFalse();
    $this->roles->remove($this->restaurant, $this->owner, $this->owner, $adminRole);
    expect($this->permissions->roles($this->restaurant, $this->owner))->toHaveCount(0)
        ->and($this->restaurant->fresh()->owner_id)->toBe($this->owner->id)
        ->and($this->permissions->has($this->restaurant, $this->owner, Permission::AccessService, $this->north))->toBeTrue();
});

test('current employment and delegation are rechecked despite stale model instances', function () {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $admin = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $admin, $adminRole);
    $emptyRevision = $this->roles->delegationList($this->restaurant, $this->owner, $admin)['revision'];
    $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [$service->id], $emptyRevision);
    expect(fn () => $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [], $emptyRevision))->toThrow(DomainException::class);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [], $this->roles->delegationList($this->restaurant, $this->owner, $admin)['revision']);
    expect(fn () => $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [$service->id], $emptyRevision))->toThrow(DomainException::class);
    expect(fn () => $this->roles->assign($this->restaurant, $admin, $this->employee, $service))->toThrow(AuthorizationException::class);

    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $service);
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => EmploymentStatus::Inactive->value]);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse()
        ->and(fn () => $this->roles->assignmentChoices($this->restaurant, $this->owner, $this->employee))->toThrow(DomainException::class)
        ->and(fn () => $this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $service))->toThrow(DomainException::class)
        ->and(fn () => $this->roles->assign($this->restaurant, $this->owner, $this->employee, $service))->toThrow(DomainException::class);
});

test('removing the final personnel grant does not resurrect former delegation on a new assignment', function () {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [$service->id], $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision']);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $admin);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    expect($this->permissions->canDelegate($this->restaurant, $this->employee, $service, Permission::AssignRoles))->toBeFalse()
        ->and($this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['roles'])->toBe([]);
});

test('restaurant and branch identity isolation is enforced independently of the navigation preference', function () {
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $foreignBranch = $other->branches()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere']);
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $foreignBranch))->toBeFalse()
        ->and($this->permissions->has($other, $this->employee, Permission::AccessService, $foreignBranch))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService))->toBeFalse();
    expect(fn () => $this->roles->removalRetainsAccess($other, $this->owner, $this->employee, $role))->toThrow(DomainException::class);
    $other->memberships()->create(['user_id' => $this->employee->id]);
    expect(fn () => $this->roles->removalRetainsAccess($other, $this->owner, $this->employee, $role))->toThrow(ModelNotFoundException::class);
});

it('retains a mixed role after closure but blocks new grants and still allows removal', function () {
    $ids = [$this->north->id, $this->south->id];
    $role = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, $ids);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->dashboardAs($this->owner, $this->restaurant)->closeBranch($this->restaurant, $this->south);
    $other = employeeAt($this->restaurant);
    expect($this->permissions->roles($this->restaurant, $this->employee)->sole()->grants['service:access']['branch_ids'])->toBe($ids)
        ->and(fn () => ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, $ids))->toThrow(DomainException::class)
        ->and(fn () => $this->roles->assign($this->restaurant, $this->owner, $other, $role))->toThrow(DomainException::class);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    $this->assertDatabaseEmpty('role_assignments');
});

it('blocks new grants after withdrawal but still allows removal', function () {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->restaurant->update(['withdrawn_at' => now()]);
    expect(fn () => ($this->createRole)(Template::ServiceAccess, Scope::AllBranches))->toThrow(DomainException::class)
        ->and(fn () => $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches))->toThrow(DomainException::class);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    expect($this->permissions->roles($this->restaurant, $this->employee))->toHaveCount(0);
});

test('the database prevents duplicate employment and cross-restaurant role assignments', function (string $case) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $employment = $this->permissions->activeEmployment($this->restaurant, $this->employee);
    expect(fn () => DB::transaction(function () use ($case, $role, $employment) {
        if ($case === 'duplicate employment') {
            Membership::create(['team_id' => $this->restaurant->id, 'user_id' => $this->employee->id]);
        } else {
            $other = Team::factory()->create();
            DB::table('role_assignments')->insert(['restaurant_id' => $other->id, 'membership_id' => $employment->id, 'role_snapshot_id' => $role->id]);
        }
    }))->toThrow(QueryException::class);
})->with(['duplicate employment', 'foreign assignment']);

it('requires each personnel permission independently when selecting roles for invitations or assignments', function (Permission $action) {
    // Hypothetical persisted grants test the authorization contract. No MVP
    // template or creation control can produce this permission subset.
    $analytical = RoleSnapshot::create([
        'restaurant_id' => $this->restaurant->id,
        'name' => 'Analytical fixture',
        'template' => Template::EmployeeAdministrator,
        'grants' => [
            'dashboard:access' => ['scope' => 'restaurant', 'branch_ids' => []],
            $action->value => ['scope' => 'restaurant', 'branch_ids' => []],
        ],
        'creation_attempt' => (string) Str::uuid(),
        'reviewed_revision' => str_repeat('0', 64),
    ]);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $unassigned = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $analytical);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [$service->id, $unassigned->id], $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision']);

    expect($this->permissions->isPersonnelAdministrator($this->restaurant, $this->employee))->toBeTrue();
    foreach ([Permission::InviteEmployees, Permission::AdministerInvitations, Permission::AssignRoles, Permission::RemoveRoles] as $candidate) {
        expect($this->permissions->canDelegate($this->restaurant, $this->employee, $service, $candidate))->toBe($candidate === $action);
    }
    foreach ([Permission::InviteEmployees, Permission::AdministerInvitations] as $invitationAction) {
        expect($this->roles->invitationRoleChoices($this->restaurant, $this->employee, $invitationAction))
            ->toBe($action === $invitationAction ? [$service->id, $unassigned->id] : []);
    }
    $target = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $target, $service);
    expect($this->roles->assignmentChoices($this->restaurant, $this->employee, $target))->toBe([
        'assignable' => $action === Permission::AssignRoles ? [$unassigned->id] : [],
        'removable' => $action === Permission::RemoveRoles ? [$service->id] : [],
    ]);
    if ($action === Permission::RemoveRoles) {
        expect($this->roles->removalRetainsAccess($this->restaurant, $this->employee, $target, $service))->toBeFalse();
    } else {
        expect(fn () => $this->roles->removalRetainsAccess($this->restaurant, $this->employee, $target, $service))->toThrow(AuthorizationException::class);
    }
})->with([Permission::InviteEmployees, Permission::RemoveRoles, Permission::AssignRoles, Permission::AdministerInvitations]);

test('a stale owner cannot create a role after ownership changes', function () {
    $review = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches, [], 'Reviewed');
    // Ownership transfer is not a product workflow in this slice. Change the
    // authoritative fixture directly to exercise confirmation-time rechecking.
    DB::table('teams')->where('id', $this->restaurant->id)->update(['owner_id' => $this->employee->id]);
    expect(fn () => $this->roles->create($this->restaurant, $this->owner, $review['definition'], $review['revision'], (string) Str::uuid()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->matchingSnapshots($this->restaurant, $this->owner, $review['definition']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('role_snapshots', 0);
});

test('an attempt cannot be reused for a different confirmed definition', function () {
    $first = new RoleDefinition($this->restaurant->id, 'First', Template::ServiceAccess, Scope::AllBranches);
    $second = new RoleDefinition($this->restaurant->id, 'Second', Template::ServiceAccess, Scope::AllBranches);
    $attempt = (string) Str::uuid();
    $this->roles->create($this->restaurant, $this->owner, $first, $first->revision(), $attempt);
    expect(fn () => $this->roles->create($this->restaurant, $this->owner, $second, $second->revision(), $attempt))->toThrow(DomainException::class);
    $this->assertDatabaseCount('role_snapshots', 1);
});

it('denies Dashboard access and management of roles and employment for a personal team even to its owner', function () {
    $personal = Team::factory()->personal()->create(['owner_id' => $this->owner->id]);
    $personal->members()->attach($this->owner);
    expect($this->permissions->has($personal, $this->owner, Permission::AccessDashboard))->toBeFalse()
        ->and($this->owner->can('createRole', $personal))->toBeFalse()
        ->and($this->owner->can('manageRoleDelegation', $personal))->toBeFalse()
        ->and($this->owner->can('viewRoleAssignments', $personal))->toBeFalse()
        ->and($this->owner->can('manageEmployment', $personal))->toBeFalse();
});

test('the minimal directory stays restaurant wide with empty or north-only delegation', function () {
    $directory = app(EmployeeAccessDirectory::class);
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $southEmployee = employeeAt($this->restaurant);
    $noEntry = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $southEmployee, $south);
    $before = $directory->employees($this->restaurant, $this->employee);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [$north->id], $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision']);

    expect($directory->employees($this->restaurant, $this->employee))->toBe($before)
        ->and(array_column($before, 'name'))->toContain($southEmployee->name, $noEntry->name)
        ->and(array_column($directory->catalog($this->restaurant, $this->employee)['roles'], 'id'))->toBe([$admin->id, $north->id, $south->id])
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse();
    $row = collect($before)->firstWhere('name', $southEmployee->name);
    expect(array_keys($row))->toBe(['membership_id', 'name', 'status', 'role_state', 'roles'])
        ->and($row['role_state'])->toBe('current')
        ->and($row['roles'])->toBe([[
            'id' => $south->id, 'name' => $south->name, 'template' => 'service_access',
            'grants' => ['service:access' => ['scope' => 'named_branches', 'branches' => [['id' => $this->south->id, 'name' => 'South']]]],
        ]]);
    // Exact projection excludes email, account/security fields and private profile data.
    expect(json_encode($before))->not->toContain($southEmployee->email, 'password', 'two_factor', 'pin', 'reason');
});

test('inactive and terminated directory roles are historical references without effective access', function (EmploymentStatus $status) {
    $role = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    // Lifecycle transitions remain outside this slice; set up their persisted result.
    $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => $status->value]);
    $row = collect(app(EmployeeAccessDirectory::class)->employees($this->restaurant, $this->owner))->firstWhere('name', $this->employee->name);

    expect($row['status'])->toBe($status->value)
        ->and($row['role_state'])->toBe('historical')
        ->and($row)->not->toHaveKey('serviceSources')
        ->and(array_column($row['roles'], 'id'))->toBe([$role->id])
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse();
})->with([EmploymentStatus::Inactive, EmploymentStatus::Terminated]);

test('catalog distinguishes duplicate unused snapshots and preserves named and future scope modes', function () {
    $directory = app(EmployeeAccessDirectory::class);
    $named = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->north->id], 'Same name');
    $all = ($this->createRole)(Template::TerminalAdministrator, Scope::AllBranches, [], 'Same name');
    $duplicate = ($this->createRole)(Template::TerminalAdministrator, Scope::AllBranches, [], 'Same name');
    $before = $directory->catalog($this->restaurant, $this->owner);
    $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future']);
    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    $catalog = $directory->catalog($this->restaurant, $this->owner);

    expect($catalog)->toBe($before)
        ->and(array_column($catalog['roles'], 'id'))->toBe([$named->id, $all->id, $duplicate->id])
        ->and(array_column($catalog['templates'], 'template'))->toBe(['service_access', 'terminal_administrator', 'employee_administrator'])
        ->and($catalog['templates'][0]['permissions'])->toBe([['permission' => 'service:access', 'branch_scoped' => true]])
        ->and($catalog['templates'][1]['permissions'])->toBe([
            ['permission' => 'dashboard:access', 'branch_scoped' => false],
            ['permission' => 'terminals:view', 'branch_scoped' => true],
            ['permission' => 'terminals:authorize', 'branch_scoped' => true],
            ['permission' => 'terminals:revoke', 'branch_scoped' => true],
        ])
        ->and($catalog['roles'][0]['grants']['dashboard:access'])->toBe(['scope' => 'restaurant', 'branches' => []])
        ->and($catalog['roles'][0]['grants']['terminals:view'])->toBe(['scope' => 'named_branches', 'branches' => [['id' => $this->north->id, 'name' => 'North']]])
        ->and($catalog['roles'][1]['grants']['terminals:view'])->toBe(['scope' => 'all_branches', 'branches' => []]);
    $this->assertDatabaseCount('role_assignments', 0);
    expect(array_keys($catalog['roles'][0]))->toBe(['id', 'name', 'template', 'grants']);
});

test('service and terminal access never imply directory or catalog visibility', function (Template $template, Scope $scope) {
    $role = ($this->createRole)($template, $scope);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $directory = app(EmployeeAccessDirectory::class);
    expect(fn () => $directory->employees($this->restaurant, $this->employee))->toThrow(AuthorizationException::class)
        ->and(fn () => $directory->catalog($this->restaurant, $this->employee))->toThrow(AuthorizationException::class);
})->with([[Template::ServiceAccess, Scope::AllBranches], [Template::TerminalAdministrator, Scope::AllBranches]]);

test('directory reads recheck revoked roles and inactive employment with stale actor instances', function (string $change) {
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $directory = app(EmployeeAccessDirectory::class);
    expect($directory->employees($this->restaurant, $this->employee))->not->toBeEmpty();
    if ($change === 'roles') {
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    } else {
        $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => EmploymentStatus::Inactive->value]);
    }
    expect(fn () => $directory->employees($this->restaurant, $this->employee))->toThrow(AuthorizationException::class)
        ->and(fn () => $directory->catalog($this->restaurant, $this->employee))->toThrow(AuthorizationException::class);
})->with(['roles', 'employment']);

test('directory and catalog cannot cross restaurants or admit personal fixtures', function () {
    $foreignOwner = User::factory()->make();
    $foreignOwner->save();
    $other = app(CreateTeam::class)->handle($foreignOwner, 'Other');
    $definition = new RoleDefinition($other->id, 'Foreign snapshot', Template::ServiceAccess, Scope::AllBranches);
    $this->roles->create($other, $foreignOwner, $definition, $definition->revision(), (string) Str::uuid());
    $directory = app(EmployeeAccessDirectory::class);

    expect(array_column($directory->employees($this->restaurant, $this->owner), 'name'))->not->toContain($foreignOwner->name)
        ->and($directory->catalog($this->restaurant, $this->owner)['roles'])->toBe([])
        ->and(fn () => $directory->employees($other, $this->owner))->toThrow(AuthorizationException::class)
        ->and(fn () => $directory->catalog($other, $this->owner))->toThrow(AuthorizationException::class);
    $personal = Team::factory()->personal()->create(['owner_id' => $this->owner->id]);
    $personal->members()->attach($this->owner);
    expect(fn () => $directory->employees($personal, $this->owner))->toThrow(AuthorizationException::class)
        ->and(fn () => $directory->catalog($personal, $this->owner))->toThrow(AuthorizationException::class);
});

test('analytical read permissions require Dashboard entry and remain independent', function (bool $dashboard, Permission $view) {
    // Isolated authorization-contract input, not an additional configurable MVP template.
    $grants = [$view->value => ['scope' => 'restaurant', 'branch_ids' => []]];
    if ($dashboard) {
        $grants['dashboard:access'] = ['scope' => 'restaurant', 'branch_ids' => []];
    }
    $role = RoleSnapshot::create([
        'restaurant_id' => $this->restaurant->id, 'name' => 'Analytical read fixture',
        'template' => Template::EmployeeAdministrator, 'grants' => $grants,
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $directory = app(EmployeeAccessDirectory::class);
    foreach (['employees' => Permission::ViewEmployees, 'catalog' => Permission::ViewRoles] as $method => $required) {
        if ($dashboard && $view === $required) {
            expect($directory->$method($this->restaurant, $this->employee))->not->toBeEmpty();
        } else {
            expect(fn () => $directory->$method($this->restaurant, $this->employee))->toThrow(AuthorizationException::class);
        }
    }
})->with([[true, Permission::ViewEmployees], [true, Permission::ViewRoles], [false, Permission::ViewEmployees], [false, Permission::ViewRoles]]);

test('removal preview compares the same permission in overlapping scope rather than role count', function (Scope $removedScope, array $removedBranches, Template $otherTemplate, Scope $otherScope, array $otherBranches, bool $retained) {
    $branchIds = fn (array $names) => array_map(fn (string $name) => $this->$name->id, $names);
    $removed = ($this->createRole)(Template::ServiceAccess, $removedScope, $branchIds($removedBranches));
    $other = ($this->createRole)($otherTemplate, $otherScope, $branchIds($otherBranches));
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $removed);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $other);

    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $removed))->toBe($retained);
    $this->assertDatabaseCount('role_assignments', 2);
})->with([
    'disjoint named scopes' => [Scope::NamedBranches, ['north'], Template::ServiceAccess, Scope::NamedBranches, ['south'], false],
    'different permissions in the same branch' => [Scope::NamedBranches, ['north'], Template::TerminalAdministrator, Scope::NamedBranches, ['north'], false],
    'different permissions even with all branches' => [Scope::AllBranches, [], Template::TerminalAdministrator, Scope::AllBranches, [], false],
    'identical distinct snapshots' => [Scope::NamedBranches, ['north'], Template::ServiceAccess, Scope::NamedBranches, ['north'], true],
    'named removal retains all branches' => [Scope::NamedBranches, ['north'], Template::ServiceAccess, Scope::AllBranches, [], true],
    'all branches removal retains only south' => [Scope::AllBranches, [], Template::ServiceAccess, Scope::NamedBranches, ['south'], true],
    'both cover current and future branches' => [Scope::AllBranches, [], Template::ServiceAccess, Scope::AllBranches, [], true],
]);

it('does not promise retained Service access when only a closed branch overlaps', function (bool $allBranches) {
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $other = $allBranches
        ? ($this->createRole)(Template::ServiceAccess, Scope::AllBranches)
        : ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    foreach ([$north, $other] as $role) {
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    }
    $this->north->update(['is_active' => false]);
    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $other))->toBeTrue();
    $this->north->forceFill(['closed_at' => now()])->save();
    foreach ([$north, $other] as $role) {
        expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $role))->toBeFalse();
    }
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $south);
    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $other))->toBeTrue();
})->with(['all branches' => true, 'named branches' => false]);

test('restaurant-level Dashboard overlap counts even when terminal branch scopes are disjoint', function () {
    $north = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->north->id]);
    $south = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    // An unused role and another employee's assignment do not retain this employee's access.
    $other = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $other, $south);
    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $north))->toBeFalse();
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $south);
    expect($this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $north))->toBeTrue();
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $north);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessDashboard))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::ViewTerminals, $this->north))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::ViewTerminals, $this->south))->toBeTrue()
        ->and(fn () => $this->roles->removalRetainsAccess($this->restaurant, $this->owner, $this->employee, $north))->toThrow(DomainException::class);
});

test('a removal preview does not preserve delegation authority for a subsequent removal', function () {
    $admin = employeeAt($this->restaurant);
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $duplicate = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $admin, $adminRole);
    foreach ([$service, $duplicate] as $role) {
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    }
    expect(fn () => $this->roles->removalRetainsAccess($this->restaurant, $admin, $this->employee, $service))->toThrow(AuthorizationException::class);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [$service->id], $this->roles->delegationList($this->restaurant, $this->owner, $admin)['revision']);
    expect($this->roles->removalRetainsAccess($this->restaurant, $admin, $this->employee, $service))->toBeTrue();
    $this->roles->setDelegationList($this->restaurant, $this->owner, $admin, [], $this->roles->delegationList($this->restaurant, $this->owner, $admin)['revision']);
    expect(fn () => $this->roles->removalRetainsAccess($this->restaurant, $admin, $this->employee, $service))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->remove($this->restaurant, $admin, $this->employee, $service))->toThrow(AuthorizationException::class);
    expect($this->permissions->roles($this->restaurant, $this->employee)->modelKeys())->toBe([$service->id, $duplicate->id]);
});

test('creation review separates restaurant Dashboard entry from complete named terminal scopes without writing', function () {
    $review = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id, $this->north->id, $this->south->id]);
    expect($review['restaurant'])->toBe(['id' => $this->restaurant->id, 'name' => 'Mechero'])
        ->and($review['suggested_name'])->toBe('Terminal administrator / North + South')
        ->and($review['definition']->name)->toBe('Terminal administrator / North + South')
        ->and($review['definition']->template)->toBe(Template::TerminalAdministrator)
        ->and($review['area_entry'])->toBe(['dashboard' => true, 'service' => false])
        ->and($review['all_branches_notice'])->toBeNull()
        ->and($review['branches'])->toBe([$this->north->id => 'North', $this->south->id => 'South'])
        ->and($review['definition']->grants)->toBe([
            'dashboard:access' => ['scope' => 'restaurant', 'branch_ids' => []],
            'terminals:view' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id, $this->south->id]],
            'terminals:authorize' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id, $this->south->id]],
            'terminals:revoke' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id, $this->south->id]],
        ])
        ->and($review['consequences'])->toBe(['read_only' => true, 'assigns_roles' => false, 'changes_delegation' => false])
        ->and($review['matches'])->toBe([]);
    $this->assertDatabaseCount('role_snapshots', 0);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);

    $created = $this->roles->create($this->restaurant, $this->owner, $review['definition'], $review['revision'], (string) Str::uuid());
    expect($created->name)->toBe($review['definition']->name)
        ->and($created->grants)->toBe($review['definition']->grants);
});

test('personnel creation review stays restaurant level with no Service or terminal entry', function () {
    $review = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::EmployeeAdministrator, Scope::Restaurant);
    expect($review['definition']->name)->toBe('Employee administrator')
        ->and($review['area_entry'])->toBe(['dashboard' => true, 'service' => false])
        ->and($review['all_branches_notice'])->toBeNull()
        ->and($review['definition']->grants)->toBe([
            'dashboard:access' => ['scope' => 'restaurant', 'branch_ids' => []],
            'roles:view' => ['scope' => 'restaurant', 'branch_ids' => []],
            'employees:view' => ['scope' => 'restaurant', 'branch_ids' => []],
            'employees:invite' => ['scope' => 'restaurant', 'branch_ids' => []],
            'invitations:view' => ['scope' => 'restaurant', 'branch_ids' => []],
            'invitations:administer' => ['scope' => 'restaurant', 'branch_ids' => []],
            'roles:assign' => ['scope' => 'restaurant', 'branch_ids' => []],
            'roles:remove' => ['scope' => 'restaurant', 'branch_ids' => []],
        ]);
});

test('review matches same names or definitions only within the supplied restaurant and permits deliberate duplicates', function () {
    $sameName = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id], 'Custom');
    $sameDefinition = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], 'Different');
    ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->north->id], 'Unrelated');
    $foreign = app(CreateTeam::class)->handle($this->owner, 'Foreign');
    $foreignReview = $this->roles->reviewCreation($foreign, $this->owner, Template::ServiceAccess, Scope::AllBranches, [], 'Custom');
    $this->roles->create($foreign, $this->owner, $foreignReview['definition'], $foreignReview['revision'], (string) Str::uuid());
    $initial = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $edited = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], '  Custom  ');

    expect($initial['definition']->name)->toBe('Service access / North')
        ->and($edited['definition']->name)->toBe('Custom')
        ->and($edited['revision'])->not->toBe($initial['revision'])
        ->and($edited['matches'])->toBe([
            ['id' => $sameName->id, 'name' => 'Custom', 'template' => 'service_access', 'grants' => ['service:access' => ['scope' => 'named_branches', 'branch_ids' => [$this->south->id]]]],
            ['id' => $sameDefinition->id, 'name' => 'Different', 'template' => 'service_access', 'grants' => ['service:access' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id]]]],
        ]);
    expect(fn () => $this->roles->create($this->restaurant, $this->owner, $edited['definition'], $initial['revision'], (string) Str::uuid()))->toThrow(DomainException::class);
    $created = $this->roles->create($this->restaurant, $this->owner, $edited['definition'], $edited['revision'], (string) Str::uuid());
    expect($created->id)->not->toBe($sameName->id)
        ->and($created->id)->not->toBe($sameDefinition->id)
        ->and($created->name)->toBe('Custom')
        ->and($sameName->fresh()->grants['service:access']['branch_ids'])->toBe([$this->south->id]);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);
});

test('creation review cannot preserve eligibility lost before confirmation', function (string $change) {
    $review = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    // Lifecycle writers are outside this slice. Mutate disposable fixtures to
    // verify that review does not reserve authority or branch selectability.
    match ($change) {
        'branch closure' => DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]),
        'withdrawal' => $this->restaurant->update(['withdrawn_at' => now()]),
        'inactive employment' => $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]),
    };

    expect(fn () => $this->roles->create($this->restaurant, $this->owner, $review['definition'], $review['revision'], (string) Str::uuid()))
        ->toThrow($change === 'inactive employment' ? AuthorizationException::class : DomainException::class);
    $this->assertDatabaseCount('role_snapshots', 0);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);
})->with(['branch closure', 'withdrawal', 'inactive employment']);

test('all-branches review remains current and future coverage after a branch is created', function () {
    $review = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches);
    $future = $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future']);
    $newReview = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::AllBranches);
    expect($review['definition']->name)->toBe('Service access / All branches')
        ->and($review['all_branches_notice'])->toBe('Includes current and future branches.')
        ->and($review['area_entry'])->toBe(['dashboard' => false, 'service' => true])
        ->and($newReview['revision'])->toBe($review['revision'])
        ->and($newReview['definition']->grants)->toBe(['service:access' => ['scope' => 'all_branches', 'branch_ids' => []]]);
    $created = $this->roles->create($this->restaurant, $this->owner, $review['definition'], $review['revision'], (string) Str::uuid());
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $created);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $future))->toBeTrue();
});

test('suggested names stay valid without truncating branch names or owner supplied names', function (string $branchName, bool $fallback) {
    $this->north->update(['name' => $branchName]);
    $review = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    expect($review['definition']->name)->toBe($fallback ? 'Service access / 1 selected branch' : 'Service access / '.$branchName)
        ->and($review['branches'][$this->north->id])->toBe($branchName);
    $edited = $this->roles->reviewCreation($this->restaurant, $this->owner, Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], str_repeat('ñ', 100));
    expect($edited['definition']->name)->toBe(str_repeat('ñ', 100));
})->with([[str_repeat('ñ', 83), false], [str_repeat('ñ', 84), true], ["North\nSide", true], ['<b>North</b>', true]]);

test('delegation reads return only current restaurant identity and selected immutable scopes without writing access', function () {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->north->id], 'Duplicate');
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches, [], 'Duplicate');
    ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id], 'Unused');
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [$all->id, $north->id], $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision']);
    $revision = $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision'];
    $foreign = app(CreateTeam::class)->handle($this->owner, 'Foreign');
    $foreign->branches()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere']);
    $foreignDefinition = new RoleDefinition($foreign->id, 'Duplicate', Template::ServiceAccess, Scope::AllBranches);
    $this->roles->create($foreign, $this->owner, $foreignDefinition, $foreignDefinition->revision(), (string) Str::uuid());
    $future = $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future']);
    // Preserve existing named references even when a branch is no longer selectable.
    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    DB::table('users')->where('id', $this->employee->id)->update(['name' => 'Current identity']);
    $this->owner->update(['current_team_id' => $foreign->id]);

    $list = $this->roles->delegationList($this->restaurant, $this->owner, $this->employee);
    expect($list)->toBe([
        'restaurant' => ['id' => $this->restaurant->id, 'name' => 'Mechero'],
        'administrator' => [
            'membership_id' => $this->permissions->activeEmployment($this->restaurant, $this->employee)->id,
            'name' => 'Current identity',
        ],
        'revision' => $revision,
        'branches' => [$this->north->id => 'North', $this->south->id => 'South', $future->id => 'Future'],
        'roles' => [
            ['id' => $north->id, 'name' => 'Duplicate', 'template' => 'terminal_administrator', 'grants' => [
                'dashboard:access' => ['scope' => 'restaurant', 'branch_ids' => []],
                'terminals:view' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id]],
                'terminals:authorize' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id]],
                'terminals:revoke' => ['scope' => 'named_branches', 'branch_ids' => [$this->north->id]],
            ]],
            ['id' => $all->id, 'name' => 'Duplicate', 'template' => 'service_access', 'grants' => [
                'service:access' => ['scope' => 'all_branches', 'branch_ids' => []],
            ]],
        ],
    ]);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $future))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::ViewTerminals, $this->north))->toBeFalse()
        ->and(fn () => $this->roles->delegationList($foreign, $this->owner, $this->employee))->toThrow(DomainException::class);
    $this->restaurant->update(['withdrawn_at' => now()]);
    expect($this->roles->delegationList($this->restaurant, $this->owner, $this->employee))->toBe($list)
        ->and(fn () => $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [], $revision))->toThrow(DomainException::class);
    $this->assertDatabaseCount('role_assignments', 1);
    $this->assertDatabaseCount('role_delegations', 2);
    $this->assertDatabaseCount('role_snapshots', 5);
});

it('rejects protected roles when confirming a delegation review outside HTTP', function () {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $review = $this->roles->reviewDelegation($this->restaurant, $this->owner, $this->employee);
    $confirm = fn (array $ids) => $this->roles->confirmDelegation($this->restaurant, $this->owner, $this->employee, $ids, $review['revision']);

    expect(fn () => $confirm([$service->id, $admin->id]))->toThrow(DomainException::class, 'Only the owner can grant employee administration.');
    $this->assertDatabaseEmpty('role_delegations');
    $confirm([$service->id]);
    expect($this->roles->reviewDelegation($this->restaurant, $this->owner, $this->employee)['selected'])->toBe([$service->id]);
});

test('delegation reads reject non-owner actors even with personnel viewing and management grants', function (string $actor) {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $other = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $other, $admin);
    expect(fn () => $this->roles->delegationList($this->restaurant, $actor === 'self' ? $this->employee : $other, $this->employee))
        ->toThrow(AuthorizationException::class);
})->with(['self', 'another administrator']);

test('delegation reads and updates reject an ineligible target using current grants and employment', function (string $target) {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $review = $this->roles->delegationList($this->restaurant, $this->owner, $this->employee);
    match ($target) {
        'owner' => $this->roles->assign($this->restaurant, $this->owner, $this->owner, $admin),
        'inactive', 'terminated' => $this->restaurant->memberships()->where('user_id', $this->employee->id)->update(['status' => $target]),
        'terminal only' => $this->roles->assign($this->restaurant, $this->owner, $this->employee, ($this->createRole)(Template::TerminalAdministrator, Scope::AllBranches, [], 'Employee administrator')),
        'ordinary employee' => null,
    };
    if (in_array($target, ['ordinary employee', 'terminal only'], true)) {
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $admin);
    }
    $user = $target === 'owner' ? $this->owner : $this->employee;
    expect(fn () => $this->roles->delegationList($this->restaurant, $this->owner, $user))->toThrow(DomainException::class)
        ->and(fn () => $this->roles->setDelegationList($this->restaurant, $this->owner, $user, [], $review['revision']))->toThrow(DomainException::class);
    $this->assertDatabaseCount('role_delegations', 0);
})->with(['owner', 'inactive', 'terminated', 'ordinary employee', 'terminal only']);

it('rechecks the explicit actor’s authority on every delegation read and update', function (string $change) {
    $admin = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $this->actingAs($this->employee);
    $initial = $this->roles->reviewDelegation($this->restaurant, $this->owner, $this->employee);
    $this->roles->confirmDelegation($this->restaurant, $this->owner, $this->employee, [$service->id], $initial['revision']);
    $review = $this->roles->delegationList($this->restaurant, $this->owner, $this->employee);
    match ($change) {
        'ownership' => DB::table('teams')->where('id', $this->restaurant->id)->update(['owner_id' => $this->employee->id]),
        'employment' => $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive->value]),
        'policy' => Gate::before(fn (User $user, string $ability) => $ability === 'manageRoleDelegation' ? false : null),
    };
    expect(fn () => $this->roles->delegationList($this->restaurant, $this->owner, $this->employee))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->reviewDelegation($this->restaurant, $this->owner, $this->employee))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [], $review['revision']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->confirmDelegation($this->restaurant, $this->owner, $this->employee, [], $review['revision']))->toThrow(AuthorizationException::class);
    $this->assertDatabaseHas('role_delegations', ['membership_id' => $review['administrator']['membership_id'], 'role_snapshot_id' => $service->id]);
})->with(['ownership', 'employment', 'policy']);

test('assignment choices preserve duplicate references and explicit restaurant context without changing access', function () {
    $first = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], 'Duplicate');
    $duplicate = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], 'Duplicate');
    $terminal = ($this->createRole)(Template::TerminalAdministrator, Scope::NamedBranches, [$this->south->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $first);
    $foreign = app(CreateTeam::class)->handle($this->owner, 'Foreign');
    $definition = new RoleDefinition($foreign->id, 'Duplicate', Template::ServiceAccess, Scope::AllBranches);
    $this->roles->create($foreign, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->owner->update(['current_team_id' => $foreign->id]);

    expect($this->roles->assignmentChoices($this->restaurant, $this->owner, $this->employee))->toBe([
        'assignable' => [$duplicate->id, $terminal->id], 'removable' => [$first->id],
    ]);
    $this->assertDatabaseCount('role_assignments', 1);
    $this->assertDatabaseCount('role_delegations', 0);
    $this->assertDatabaseCount('role_snapshots', 4);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $duplicate);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $first);
    expect($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->south))->toBeFalse();
});

test('assignment choices keep branch preparation separate from closed scopes and protective removal', function () {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $mixed = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $actor = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $actor, $adminRole);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $actor, [$north->id, $mixed->id, $south->id, $all->id], $this->roles->delegationList($this->restaurant, $this->owner, $actor)['revision']);
    $this->north->update(['is_active' => false]);
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $this->employee))->toBe([
        'assignable' => [$mixed->id, $south->id, $all->id], 'removable' => [$north->id],
    ]);
    $url = route('delegation.edit', [$this->restaurant, $this->permissions->activeEmployment($this->restaurant, $actor)->id]);
    $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertInertia(fn ($page) => $page
        ->where('roles.0.removalOnly', false)->where('roles.1.removalOnly', false));
    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    $this->get($url)->assertInertia(fn ($page) => $page
        ->where('roles.0.removalOnly', true)->where('roles.1.removalOnly', true)
        ->where('roles.2.removalOnly', false)->where('roles.3.removalOnly', false));
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $this->employee))->toBe([
        'assignable' => [$south->id, $all->id], 'removable' => [$north->id],
    ])->and(fn () => $this->roles->assign($this->restaurant, $actor, $this->employee, $mixed))->toThrow(DomainException::class);
    $this->restaurant->update(['withdrawn_at' => now()]);
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $this->employee))->toBe([
        'assignable' => [], 'removable' => [$north->id],
    ])->and(fn () => $this->roles->assign($this->restaurant, $actor, $this->employee, $south))->toThrow(DomainException::class)
        ->and($mixed->fresh()->grants['service:access']['branch_ids'])->toBe([$this->north->id, $this->south->id]);
    $this->assertDatabaseCount('role_assignments', 2);
    $this->roles->remove($this->restaurant, $actor, $this->employee, $north);
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $this->employee))->toBe(['assignable' => [], 'removable' => []]);
    $this->assertDatabaseCount('role_assignments', 1);
});

test('assignment choices cannot authorize stale writes after delegation or target changes', function (string $change) {
    $adminRole = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $actor = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $actor, $adminRole);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $south);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $actor, [$north->id, $south->id], $this->roles->delegationList($this->restaurant, $this->owner, $actor)['revision']);
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $this->employee))->toBe([
        'assignable' => [$north->id], 'removable' => [$south->id],
    ]);
    if ($change === 'delegation revocation') {
        $this->roles->setDelegationList($this->restaurant, $this->owner, $actor, [], $this->roles->delegationList($this->restaurant, $this->owner, $actor)['revision']);
    } else {
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $adminRole);
    }
    expect($this->roles->assignmentChoices($this->restaurant, $actor, $this->employee))->toBe(['assignable' => [], 'removable' => []])
        ->and(fn () => $this->roles->assign($this->restaurant, $actor, $this->employee, $north))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->roles->remove($this->restaurant, $actor, $this->employee, $south))->toThrow(AuthorizationException::class)
        ->and($this->permissions->roles($this->restaurant, $this->employee)->sortBy('id')->modelKeys())
        ->toBe($change === 'delegation revocation' ? [$south->id] : [$adminRole->id, $south->id]);
})->with(['delegation revocation', 'target promotion']);

test('assignment choices require current Dashboard employment and an active restaurant target', function (string $case) {
    $actor = $this->owner;
    $target = $this->employee;
    if ($case === 'no Dashboard') {
        $actor = employeeAt($this->restaurant);
        $service = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
        $this->roles->assign($this->restaurant, $this->owner, $actor, $service);
    } elseif ($case === 'inactive actor') {
        $this->restaurant->memberships()->where('user_id', $actor->id)->update(['status' => EmploymentStatus::Inactive->value]);
    } elseif ($case === 'foreign actor') {
        $actor = User::factory()->make();
        $actor->save();
    } elseif ($case === 'foreign target') {
        $target = employeeAt(app(CreateTeam::class)->handle($this->owner, 'Foreign'));
    } else {
        $this->restaurant->memberships()->where('user_id', $target->id)->update(['status' => $case]);
    }
    expect(fn () => $this->roles->assignmentChoices($this->restaurant, $actor, $target))
        ->toThrow(in_array($case, ['no Dashboard', 'inactive actor', 'foreign actor'], true) ? AuthorizationException::class : DomainException::class);
})->with(['no Dashboard', 'inactive actor', 'foreign actor', 'foreign target', 'inactive', 'terminated']);

it('limits invitation role choices to the acting administrator and their current delegation list', function (Permission $action) {
    $administrator = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], 'Same name');
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $terminal = ($this->createRole)(Template::TerminalAdministrator, Scope::AllBranches);
    $duplicate = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id], 'Same name');
    $otherActor = employeeAt($this->restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $administrator);
    $this->roles->assign($this->restaurant, $this->owner, $otherActor, $administrator);
    expect($this->roles->invitationRoleChoices($this->restaurant, $this->employee, $action))->toBe([]);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [$administrator->id, $north->id, $terminal->id, $duplicate->id], $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision']);
    $this->roles->setDelegationList($this->restaurant, $this->owner, $otherActor, [$south->id], $this->roles->delegationList($this->restaurant, $this->owner, $otherActor)['revision']);
    $otherRestaurant = app(CreateTeam::class)->handle($this->employee, 'Other');
    $definition = new RoleDefinition($otherRestaurant->id, 'Foreign', Template::ServiceAccess, Scope::AllBranches);
    $foreignRole = $this->roles->create($otherRestaurant, $this->employee, $definition, $definition->revision(), (string) Str::uuid());
    $this->employee->switchTeam($otherRestaurant);

    expect($this->roles->invitationRoleChoices($this->restaurant, $this->employee, $action))->toBe([$north->id, $terminal->id, $duplicate->id])
        ->and($this->roles->invitationRoleChoices($this->restaurant, $otherActor, $action))->toBe([$south->id])
        ->and($this->roles->invitationRoleChoices($otherRestaurant, $this->employee, $action))->toBe([$foreignRole->id])
        ->and($this->roles->invitationRoleChoices($this->restaurant, $this->owner, $action))
        ->toBe([$administrator->id, $north->id, $south->id, $terminal->id, $duplicate->id])
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AccessService, $this->north))->toBeFalse()
        ->and($this->permissions->has($this->restaurant, $this->employee, Permission::AuthorizeTerminals, $this->south))->toBeFalse();
    $this->assertDatabaseCount('employee_invitations', 0);
    $this->assertDatabaseCount('role_assignments', 2);
    $this->assertDatabaseCount('role_delegations', 5);

    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [], $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision']);
    expect($this->roles->invitationRoleChoices($this->restaurant, $this->employee, $action))->toBe([])
        ->and($this->permissions->canDelegate($this->restaurant, $this->employee, $north, $action))->toBeFalse()
        ->and($this->roles->invitationRoleChoices($this->restaurant, $otherActor, $action))->toBe([$south->id]);
})->with([Permission::InviteEmployees, Permission::AdministerInvitations]);

it('offers non-active branch roles for invitations but excludes whole closed scopes and withdrawn restaurants', function (Permission $action) {
    $north = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id]);
    $mixed = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->north->id, $this->south->id]);
    $south = ($this->createRole)(Template::ServiceAccess, Scope::NamedBranches, [$this->south->id]);
    $all = ($this->createRole)(Template::ServiceAccess, Scope::AllBranches);
    $personnel = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->north->update(['is_active' => false]);
    expect($this->roles->invitationRoleChoices($this->restaurant, $this->owner, $action))->toBe([$north->id, $mixed->id, $south->id, $all->id, $personnel->id]);

    DB::table('branches')->where('id', $this->north->id)->update(['closed_at' => now()]);
    expect($this->roles->invitationRoleChoices($this->restaurant, $this->owner, $action))->toBe([$south->id, $all->id, $personnel->id])
        ->and($mixed->fresh()->grants['service:access']['branch_ids'])->toBe([$this->north->id, $this->south->id]);
    DB::table('teams')->where('id', $this->restaurant->id)->update(['withdrawn_at' => now()]);
    expect($this->roles->invitationRoleChoices($this->restaurant, $this->owner, $action))->toBe([]);
    $this->assertDatabaseCount('employee_invitations', 0);
    $this->assertDatabaseCount('role_assignments', 0);
})->with([Permission::InviteEmployees, Permission::AdministerInvitations]);

it('rejects invitation role selection when the actor has the action permission without Dashboard entry', function (Permission $action) {
    // Analytical independent grant; no MVP template offers this subset.
    $role = RoleSnapshot::create([
        'restaurant_id' => $this->restaurant->id, 'name' => 'Analytical invitation fixture',
        'template' => Template::EmployeeAdministrator,
        'grants' => [$action->value => ['scope' => 'restaurant', 'branch_ids' => []]],
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    expect(fn () => $this->roles->invitationRoleChoices($this->restaurant, $this->employee, $action))->toThrow(AuthorizationException::class);
})->with([Permission::InviteEmployees, Permission::AdministerInvitations]);

it('rejects invitation role selection when the actor no longer has active employment in the restaurant', function (string $case) {
    $role = ($this->createRole)(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    if ($case === 'foreign') {
        $actor = employeeAt(app(CreateTeam::class)->handle($this->owner, 'Other'));
    } else {
        $actor = $this->employee;
        $this->restaurant->memberships()->where('user_id', $actor->id)->update(['status' => $case]);
    }
    expect(fn () => $this->roles->invitationRoleChoices($this->restaurant, $actor, Permission::InviteEmployees))->toThrow(AuthorizationException::class);
})->with(['inactive', 'terminated', 'foreign']);

it('rejects invitation role selection when the restaurant is personal, deleted or nonexistent', function (string $context) {
    if ($context === 'personal') {
        DB::table('teams')->where('id', $this->restaurant->id)->update(['is_personal' => true]);
    } elseif ($context === 'deleted') {
        $this->restaurant->delete();
    } else {
        $this->restaurant->id = Team::max('id') + 1;
    }
    expect(fn () => $this->roles->invitationRoleChoices($this->restaurant, $this->owner, Permission::InviteEmployees))->toThrow(ModelNotFoundException::class);
})->with(['personal', 'deleted', 'nonexistent']);

it('rejects invitation role selection when the requested action is not invitation issuance or replacement', function (Permission $action) {
    expect(fn () => $this->roles->invitationRoleChoices($this->restaurant, $this->owner, $action))->toThrow(InvalidArgumentException::class);
})->with([Permission::AssignRoles, Permission::ViewInvitations]);
