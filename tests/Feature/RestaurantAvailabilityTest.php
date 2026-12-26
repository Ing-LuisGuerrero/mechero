<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\BranchState;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Branch;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\EmployeeInvitations;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use App\Services\ServicePinStore;
use App\Services\TerminalSessions;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Rosa']);
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Mirto', 'mirto', 'centro');
    $this->branch = $this->restaurant->branches()->sole();
    $this->index = '/mirto/establishment';
    $this->dashboardAs($this->owner, $this->restaurant)->from($this->index);
    $this->review = fn () => $this->get($this->index)->assertOk()->inertiaProps('availability');
    $this->confirm = fn () => ['revision' => ($this->review)()['revision'], 'confirmed' => true, 'password' => 'password'];
    $this->reactivateRestaurant = function () {
        $this->post("$this->index/reactivate", ($this->confirm)())->assertRedirect($this->index)->assertSessionHasNoErrors();
        $page = $this->get($this->index)->assertOk();
        $this->withHeader('X-Dashboard-Context', $page->inertiaProps('dashboard.binding'));
    };
    $this->roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($this->restaurant->id, 'Floor', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
    $this->role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->employee = User::factory()->create(['name' => 'Lina']);
    $this->member = $this->restaurant->memberships()->create(['user_id' => $this->employee->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->role);
});

it('withdraws all locations and requires a separate staff review before each branch can serve again', function () {
    $this->restaurant->forceFill(['country' => 'MX', 'currency' => 'MXN'])->save();
    $product = $this->restaurant->products()->create(['name' => 'Water', 'price' => '12', 'currency' => 'MXN',
        'category_id' => $this->restaurant->categories()->create(['name' => 'Drinks'])->id]);
    $product->publish($product->draftRevision());
    $this->branch->forceFill(['location' => ['city' => 'Monterrey', 'address' => 'Plaza 12'], 'time_zone' => 'America/Monterrey',
        'weekly_hours' => array_fill_keys(Branch::WEEKDAYS, ['mode' => 'all_day', 'periods' => []]), 'takeaway' => true,
        'is_active' => true, 'resource_period_started_at' => now()->subWeek()])->save();
    $started = $this->branch->refresh()->resource_period_started_at;
    $other = app(CreateTeam::class)->handle($this->employee, 'Other');
    $elsewhere = $other->branches()->sole();
    $elsewhere->update(['is_active' => true]);
    $west = $this->restaurant->createPendingBranch('west');
    $west->update(['is_active' => true]);
    $pending = $this->restaurant->createPendingBranch('north');
    $closed = $this->restaurant->createPendingBranch('south');
    $this->closeBranch($this->restaurant, $closed);
    config(['auth.service_pin_keys' => base64_encode(random_bytes(32)), 'auth.guards.personal_service.allow_insecure_cookies' => true]);
    $this->withCookie('mechero_personal_service_local', app(PersonalServiceSessions::class)->authenticateWithPassword($this->employee->email, 'password'));
    $personal = "/service/mirto/branches/{$this->branch->id}";
    $this->get($personal)->assertOk();
    app(ServicePinStore::class)->replace($this->member, '047293');
    ServiceTerminal::forceCreate(['name' => 'Desk', 'branch_id' => $this->branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', 'desk')]);
    $sessions = app(TerminalSessions::class);
    $names = fn () => array_column($sessions->screen($this->restaurant, 'desk')['names'], 'selection', 'name');
    expect($sessions->unlock($this->restaurant, 'desk', $names()['Lina'], '047293'))->toBeTrue();
    $this->get('/mirto/menu/centro')->assertSee('Water');

    $this->withdrawRestaurant($this->restaurant);
    $this->assertDatabaseEmpty('terminal_employee_sessions');
    $this->get($personal)->assertRedirect('/service?unavailable=1');
    $this->get("/service/other/branches/$elsewhere->id")->assertOk();
    foreach (['centro', 'west', 'north', 'south'] as $slug) {
        $this->get("/mirto/menu/$slug")->assertSee('This restaurant is unavailable.')->assertDontSee('Water')->assertDontSee('MXN')->assertDontSee('/mirto/menu/');
    }
    $this->post("$this->index/branches/centro/activate")->assertForbidden();
    $this->restaurant->refresh()->forceFill(['withdrawn_at' => now()->subYears(3)])->save();
    ($this->reactivateRestaurant)();

    expect($this->branch->refresh()->state())->toBe(BranchState::Suspended)
        ->and($west->fresh()->state())->toBe(BranchState::Suspended)
        ->and($pending->fresh()->state())->toBe(BranchState::Pending)
        ->and($pending->fresh()->requires_access_review)->toBeTrue()
        ->and($closed->fresh()->state())->toBe(BranchState::Closed);
    $this->get($personal)->assertRedirect('/service?unavailable=1');
    $this->get('/mirto/menu/centro')->assertDontSee('Water');
    $review = collect($this->get($this->index)->inertiaProps('branches'))->sole('slug', 'centro');
    expect(array_column($review['serviceRoster'], 'name'))->toEqualCanonicalizing(['Rosa', 'Lina']);
    $input = ['revision' => $review['activationRevision'], 'confirmed' => true];
    $this->post("$this->index/branches/centro/activate", $input)->assertSessionHasErrors('revision');
    $this->post("$this->index/branches/centro/activate", $input + ['access_reviewed' => true])->assertSessionHasNoErrors();
    $this->get('/mirto/menu/centro')->assertSee('Water');
    $this->get('/mirto/menu/west')->assertDontSee('Water');
    $this->get($personal)->assertRedirect(route('service-sign-in', ['restaurant' => 'mirto', 'branch' => $this->branch->id]));
    $this->get("/service/other/branches/$elsewhere->id")->assertOk();
    expect($this->branch->fresh()->resource_period_started_at)->toEqual($started)
        ->and($sessions->screen($this->restaurant, 'desk')['actor'])->toBeNull()
        ->and($sessions->unlock($this->restaurant, 'desk', $names()['Lina'], '047293'))->toBeTrue();
});

it('cancels both kinds of pending offer and keeps protective actions available while grants are blocked', function () {
    $inactive = $this->restaurant->memberships()->create(['user_id' => User::factory()->create()->id, 'status' => EmploymentStatus::Inactive]);
    $manage = route('reactivation.edit', [$this->restaurant, $inactive->id]);
    $page = $this->get($manage)->assertOk();
    $this->post($manage, ['action' => 'send', 'roles' => [$this->role->id], 'attempt' => $page->inertiaProps('attempt'),
        'revision' => $page->inertiaProps('revision')])->assertSessionHasNoErrors();
    $old = ($this->confirm)();
    app(EmployeeInvitations::class)->issue($this->restaurant, $this->owner, 'invite@example.test', $this->role->id, (string) Str::uuid());
    $this->post("$this->index/withdraw", $old)->assertSessionHasErrors('revision');
    expect(($this->review)())->toMatchArray(['invitations' => 1, 'reactivations' => 1]);
    $this->withdrawRestaurant($this->restaurant);
    expect(EmployeeInvitation::sole()->status)->toBe('cancelled')->and(EmployeeReactivation::sole()->status)->toBe('cancelled');
    $this->get(route('employees', $this->restaurant))->assertInertia(fn ($page) => $page->where('reactivationTargets', []));
    $this->post('/mirto/employees/invitations')->assertForbidden();
    $this->get($manage)->assertForbidden();
    $this->post($manage)->assertForbidden();
    $this->withCredentials()->postJson('/mirto/roles/review')->assertForbidden();
    $url = "/mirto/employees/{$this->member->id}/roles";
    $revision = $this->get($url)->assertOk()->inertiaProps('revision');
    $return = ($this->confirm)();
    $this->delete("$url/{$this->role->id}", compact('revision'))->assertSessionHasNoErrors();
    $this->put("$url/{$this->role->id}")->assertForbidden();
    $this->post("$this->index/reactivate", $return)->assertSessionHasErrors('revision');
    expect($this->restaurant->fresh()->withdrawn_at)->not->toBeNull();
    foreach (['deactivate', 'terminate'] as $action) {
        $change = "/mirto/employees/{$this->member->id}/$action";
        $review = $this->get($change)->inertiaProps('employee');
        $this->post($change, ['revision' => $review['revision'], 'attempt' => $review['attempt'], 'confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    }
    ($this->reactivateRestaurant)();
    expect($this->member->fresh()->status)->toBe(EmploymentStatus::Terminated)
        ->and($inactive->fresh()->status)->toBe(EmploymentStatus::Inactive)
        ->and(EmployeeInvitation::sole()->status)->toBe('cancelled')->and(EmployeeReactivation::sole()->status)->toBe('cancelled');
    $this->assertDatabaseEmpty('role_assignments');
});

it('shows the owner current assignments and delegation lists without giving administrators control of restaurant availability', function () {
    $definition = new RoleDefinition($this->restaurant->id, 'Manager', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
    $admin = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $admin);
    $revision = $this->roles->delegationList($this->restaurant, $this->owner, $this->employee)['revision'];
    $this->roles->setDelegationList($this->restaurant, $this->owner, $this->employee, [$this->role->id], $revision);
    $this->restaurant->memberships()->create(['user_id' => User::factory()->create()->id, 'status' => EmploymentStatus::Inactive]);
    foreach (['withdraw', 'reactivate'] as $action) {
        $data = ($this->confirm)();
        $this->dashboardAs($this->employee, $this->restaurant)->get('/mirto/employees')->assertOk();
        $this->get($this->index)->assertForbidden();
        $this->post("$this->index/$action", $data)->assertForbidden();
        $this->dashboardAs($this->owner, $this->restaurant);
        if ($action === 'withdraw') {
            $this->withdrawRestaurant($this->restaurant);
        }
    }
    $employees = ($this->review)()['employees'];
    expect($employees)->toHaveCount(2)
        ->and($employees[0])->toMatchArray(['name' => 'Rosa', 'owner' => true])
        ->and($employees[1])->toMatchArray(['name' => 'Lina', 'owner' => false])
        ->and(array_column($employees[1]['roles'], 'name'))->toBe(['Floor', 'Manager'])
        ->and($employees[1]['delegated'])->toBe([$employees[1]['roles'][0]]);
    ($this->reactivateRestaurant)();
    $list = $this->roles->delegationList($this->restaurant, $this->owner, $this->employee);
    expect(array_column($list['roles'], 'id'))->toBe([$this->role->id]);
});

it('lets an employee leave during withdrawal without restoring their membership on return', function () {
    $this->withdrawRestaurant($this->restaurant);
    $url = route('teams.leave', $this->restaurant);
    $review = $this->freshAccountAs($this->employee)->get($url)->assertOk()->inertiaProps('employee');
    $this->delete($url, $review + ['confirmed' => true, 'password' => 'password'])
        ->assertRedirect(route('teams.index'))->assertSessionHasNoErrors();
    $this->get($this->index)->assertForbidden();
    $this->dashboardAs($this->owner, $this->restaurant);
    expect(array_column(($this->review)()['employees'], 'name'))->toBe(['Rosa']);
    ($this->reactivateRestaurant)();
    expect($this->member->fresh()->status)->toBe(EmploymentStatus::Terminated);
});

it('requires a fresh review, explicit confirmation, password and configured second factor to :dataset', function (string $action) {
    if ($action === 'reactivate') {
        $this->withdrawRestaurant($this->restaurant);
    }
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['single-use']))])->save();
    $url = "$this->index/$action";
    $data = ($this->confirm)();
    $recovery = ['recovery_code' => 'single-use'];
    $this->post($url, ['confirmed' => false] + $data + $recovery)->assertSessionHasErrors('confirmed')->assertSessionMissing('_old_input');
    $this->post($url, ['password' => 'wrong'] + $data + $recovery)->assertSessionHasErrors('password')->assertSessionMissing('_old_input');
    $this->post($url, $data)->assertSessionHasErrors('password');
    $this->post($url, $data + $recovery + ['code' => '123456'])->assertSessionHasErrors('code');
    if ($action === 'withdraw') {
        $this->restaurant->createPendingBranch('west');
    } else {
        $this->member->update(['status' => EmploymentStatus::Inactive]);
    }
    $this->post($url, $data + $recovery)->assertSessionHasErrors('revision');
    expect($this->owner->fresh()->recoveryCodes())->toContain('single-use')->and($this->restaurant->fresh()->withdrawn_at !== null)->toBe($action === 'reactivate');
    $this->post($url, ($this->confirm)() + $recovery)->assertSessionHasNoErrors();
    expect($this->owner->fresh()->recoveryCodes())->not->toContain('single-use')->and($this->restaurant->fresh()->withdrawn_at !== null)->toBe($action === 'withdraw');
})->with(['withdraw', 'reactivate']);

it('rejects earlier confirmations and Dashboard forms after a return even if nothing else changed', function () {
    $page = $this->get($this->index);
    $original = ($this->confirm)();
    $this->post("$this->index/reactivate", $original)->assertForbidden();
    $this->withdrawRestaurant($this->restaurant);
    $return = ($this->confirm)();
    $this->post("$this->index/withdraw", $original)->assertForbidden();
    ($this->reactivateRestaurant)();
    $this->post("$this->index/withdraw", $original)->assertSessionHasErrors('revision');
    $this->post("$this->index/branches", ['branch_slug' => 'old', 'revision' => $page->inertiaProps('revision')],
        ['X-Dashboard-Context' => $page->inertiaProps('dashboard.binding')])->assertForbidden();
    $this->withdrawRestaurant($this->restaurant);
    $this->post("$this->index/reactivate", $return)->assertSessionHasErrors('revision');
    expect($this->restaurant->fresh()->withdrawn_at)->not->toBeNull();
});

it('refuses to :dataset when the owner loses authority before confirmation', function (string $action, string $loss) {
    if ($action === 'reactivate') {
        $this->withdrawRestaurant($this->restaurant);
    }
    $data = ($this->confirm)();
    match ($loss) {
        'ownership' => $this->restaurant->update(['owner_id' => $this->employee->id]),
        'employment' => $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive]),
        'verification' => $this->owner->forceFill(['email_verified_at' => null])->save(),
        'session' => $this->withHeader('X-Dashboard-Context', 'stale'),
    };
    $this->post("$this->index/$action", $data)->assertForbidden();
    expect($this->restaurant->fresh()->withdrawn_at !== null)->toBe($action === 'reactivate');
})->with(['withdraw', 'reactivate'])->with(['ownership', 'employment', 'verification', 'session']);
