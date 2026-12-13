<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Http\DashboardCookies;
use App\Models\RoleSnapshot;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\RoleAdministration;
use App\Services\TerminalEmployees;
use App\Services\TerminalPairing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-31 23:59:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Casa');
    $this->north = $this->restaurant->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $this->south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south']);
    $this->terminal = fn ($branch) => ServiceTerminal::forceCreate(['name' => 'Counter', 'branch_id' => $branch->id,
        'authorized_at' => $this->time, 'credential_hash' => hash('sha256', random_bytes(32))]);
    $this->device = ($this->terminal)($this->north);
    $this->proof = bin2hex(random_bytes(32));
    $this->device->forceFill(['credential_hash' => hash('sha256', $this->proof)])->save();
    $this->selection = app(TerminalEmployees::class);
    $this->url = route('terminals.index', [$this->restaurant, $this->north->id]);
    $this->target = $this->url.'/'.$this->device->id;
    $this->employee = User::factory()->create();
    $this->restaurant->memberships()->create(['user_id' => $this->employee->id]);
    $this->roles = app(RoleAdministration::class);
    $this->grant = function (AccessPermission $permission) {
        $definition = new RoleDefinition($this->restaurant->id, 'Terminal', RoleTemplate::TerminalAdministrator, PermissionScope::NamedBranches, [$this->north->id]);
        $role = RoleSnapshot::create(['restaurant_id' => $this->restaurant->id, 'template' => $definition->template, 'name' => $definition->name,
            'grants' => array_intersect_key($definition->grants, array_flip([AccessPermission::AccessDashboard->value, $permission->value])),
            'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => $definition->revision()]);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);

        return $role;
    };
    $this->withCredentials();
});

it('clears expired terminal credentials before erasing the device metadata thirty days later', function () {
    $revoked = ($this->terminal)($this->south);
    $revoked->forceFill(['revoked_at' => $this->time, 'credential_hash' => null])->save();
    $this->time = $this->time->addDays(30)->subMicrosecond();
    $this->artisan('employees:prune')->assertSuccessful();
    expect($this->device->fresh()->credential_hash)->not->toBeNull()->and($revoked->fresh())->not->toBeNull();
    $this->time = $this->time->addMicrosecond();
    $this->artisan('employees:prune')->assertSuccessful();
    expect($this->device->fresh()->credential_hash)->toBeNull()->and($revoked->fresh())->toBeNull();
    $later = ($this->terminal)($this->south);
    $this->time = $this->time->addDays(30);
    $this->artisan('employees:prune')->assertSuccessful();
    expect($this->device->fresh())->toBeNull()->and($later->fresh())->not->toBeNull();
});

it('lists only eligible names and verifies just the selected employee until branch access changes', function () {
    $this->employee->update(['name' => $this->owner->name]);
    $dashboard = ($this->grant)(AccessPermission::ViewTerminals);
    $names = fn () => $this->selection->names($this->restaurant, $this->proof);
    expect($names())->toHaveCount(1);
    $grant = function ($branch) {
        $definition = new RoleDefinition($this->restaurant->id, 'Service', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$branch->id]);
        $role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);

        return $role;
    };
    $south = $grant($this->south);
    expect($names())->toHaveCount(1);
    $north = $grant($this->north);
    [$owner, $employee] = $names();
    expect(array_keys($employee))->toBe(['name', 'selection'])
        ->and($employee['name'])->toBe($owner['name'])->and($employee['selection'])->not->toBe($owner['selection']);
    $verify = fn ($entry, $check) => $this->selection->verifySelection($this->restaurant, $this->proof, $entry['selection'], $check);
    expect($verify($owner, fn () => true)->id)->toBe($this->owner->id)
        ->and($verify($employee, fn () => true)->id)->toBe($this->employee->id)
        ->and($verify($employee, fn ($restaurant, $user) => $user->is($this->owner)))->toBeNull();
    $overlap = $grant($this->north);
    foreach ([$south, $dashboard, $overlap] as $unrelated) {
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $unrelated);
        expect($names())->toBe([$owner, $employee]);
    }
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $north);
    expect($verify($employee, fn () => throw new LogicException))->toBeNull()->and($names())->toBe([$owner]);
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $north);
    expect($verify($employee, fn () => throw new LogicException))->toBeNull()
        ->and($verify($names()[1], fn () => true)->id)->toBe($this->employee->id);
});

it('rejects a terminal selection from before deactivation even when the same employee returns with the same role', function () {
    $definition = new RoleDefinition($this->restaurant->id, 'Service', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
    $role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $role);
    $this->employee->update(['name' => 'Returning employee']);
    $names = fn () => array_column($this->selection->names($this->restaurant, $this->proof), 'selection', 'name');
    $before = $names();
    $member = $this->restaurant->memberships()->where('user_id', $this->employee->id)->sole();
    $member->update(['status' => EmploymentStatus::Inactive]);
    $member->update(['status' => EmploymentStatus::Active]);

    $after = $names();
    expect($after[$this->owner->name])->toBe($before[$this->owner->name])
        ->and($this->selection->verifySelection($this->restaurant, $this->proof, $before[$this->employee->name], fn () => throw new LogicException))->toBeNull()
        ->and($this->selection->verifySelection($this->restaurant, $this->proof, $after[$this->employee->name], fn () => true)->id)->toBe($this->employee->id);
});

it('blocks names and verification after :dataset', function (string $change) {
    $entry = $this->selection->names($this->restaurant, $this->proof)[0]['selection'];
    match ($change) {
        'expiry' => $this->time = $this->time->addDays(30),
        'withdrawal' => $this->restaurant->update(['withdrawn_at' => $this->time]),
        'suspension' => $this->north->update(['is_active' => false]),
        'closure' => $this->north->forceFill(['closed_at' => $this->time])->save(),
        'rotation' => $this->device->forceFill(['credential_hash' => hash('sha256', random_bytes(32))])->save(),
        'revocation' => $this->device->forceFill(['revoked_at' => $this->time])->save(),
        'restaurant change' => $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Other'),
    };
    expect(fn () => $this->selection->names($this->restaurant, $this->proof))->toThrow(HttpException::class)
        ->and(fn () => $this->selection->verifySelection($this->restaurant, $this->proof, $entry, fn () => throw new LogicException))->toThrow(HttpException::class);
})->with(['expiry', 'withdrawal', 'suspension', 'closure', 'rotation', 'revocation', 'restaurant change']);

it('rejects another device’s selection and expiry during verification', function () {
    $entry = $this->selection->names($this->restaurant, $this->proof)[0]['selection'];
    $proof = bin2hex(random_bytes(32));
    ($this->terminal)($this->north)->forceFill(['credential_hash' => hash('sha256', $proof)])->save();
    expect($this->selection->verifySelection($this->restaurant, $proof, $entry, fn () => throw new LogicException))->toBeNull();
    $result = $this->selection->verifySelection($this->restaurant, $this->proof, $entry, function () {
        $this->time = $this->time->addDays(30);

        return true;
    });
    expect($result)->toBeNull();
});

it('lists only the authorized branch and distinguishes duplicate names without revealing credentials', function () {
    $other = ($this->terminal)($this->north);
    ($this->terminal)($this->south);
    ($this->grant)(AccessPermission::ViewTerminals);
    config(['auth.guards.dashboard.allow_insecure_cookies' => true]);
    $this->actingAs($this->owner)->getJson($this->url)->assertUnauthorized();
    $devices = $this->dashboardAs($this->employee, $this->restaurant)->getJson($this->url)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'terminals')->json('terminals');
    expect(array_column($devices, 'id'))->toBe([$this->device->id, $other->id])
        ->and($devices[0])->toBe(['id' => $this->device->id, 'name' => 'Counter', 'branch' => ['id' => $this->north->id, 'name' => 'North'],
            'status' => 'authorized', 'authorized_at' => $this->time->toISOString(), 'expires_at' => '2027-01-30T23:59:00.123456Z']);
    $this->getJson(route('terminals.index', [$this->restaurant, $this->south->id]))->assertForbidden();
    $this->getJson($this->target.'/revocation')->assertForbidden();
    $this->deleteJson($this->target)->assertForbidden();
    $this->get(route('terminal-management', $this->restaurant))->assertInertia(fn ($page) => $page->component('terminals')
        ->missing('auth')->missing('teams')->has('dashboard.terminalBranches', 1)
        ->where('dashboard.terminalBranches.0.name', 'North')->where('dashboard.terminalBranches.0.revoke', false));
    $this->withHeader('X-Dashboard-Context', 'stale')->getJson($this->url)->assertForbidden();
});

it('allows pairing without list permission and rechecks the administrator’s branch authority at completion', function () {
    $role = ($this->grant)(AccessPermission::AuthorizeTerminals);
    $credential = app(DashboardSessions::class)->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_dashboard', $credential)->withSession(['_token' => 'csrf'])
        ->withHeaders(['Origin' => secure_url('/'), 'X-CSRF-TOKEN' => 'csrf', 'X-Dashboard-Context' => app(DashboardCookies::class)->restaurantBinding($this->restaurant, $credential)]);
    $pairing = app(TerminalPairing::class);
    $browser = hash('sha256', 'terminal');
    $stage = $pairing->start($browser);
    $request = $pairing->pending($browser);
    $data = ['code' => $request['code'], 'name' => 'Patio'];
    $url = str_replace('http:', 'https:', $this->url);
    $this->getJson($url)->assertForbidden();
    $this->postJson(str_replace("/{$this->north->id}/terminals", "/{$this->south->id}/terminals", $url).'/pair', $data)->assertForbidden();
    $revision = $this->postJson($url.'/pair', $data)->assertOk()->json('revision');
    $this->postJson($url.'/confirm', $data + ['identifier' => $request['identifier'], 'revision' => $revision, 'password' => 'password', 'confirmed' => true])->assertOk();
    ($this->grant)(AccessPermission::ViewTerminals);
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    expect(fn () => $pairing->complete($browser, $data['code'], $revision, $stage['proof']))->toThrow(HttpException::class);
});

it('lets a revoke-only administrator confirm one device even after closure and withdrawal', function () {
    ($this->grant)(AccessPermission::RevokeTerminals);
    $other = ($this->terminal)($this->north);
    $this->dashboardAs($this->owner, $this->restaurant)->closeBranch($this->restaurant, $this->north);
    $this->getJson($this->url)->assertOk()->assertJsonCount(2, 'terminals');
    $this->withdrawRestaurant($this->restaurant);
    $this->dashboardAs($this->employee, $this->restaurant)->getJson($this->url)->assertForbidden();
    $review = $this->getJson($this->target.'/revocation')->assertOk()->assertJsonMissingPath('credential_hash')->json('revision');
    $this->deleteJson($this->target, ['revision' => $review])->assertUnprocessable();
    $data = ['confirmed' => true, 'revision' => $review];
    $this->deleteJson($this->url.'/'.$other->id, $data)->assertConflict();
    $this->deleteJson($this->target, $data)->assertJsonPath('status', 'revoked');
    $this->time = $this->time->addMinute();
    $this->deleteJson($this->target, $data)->assertJsonPath('status', 'revoked');
    expect($this->device->refresh()->credential_hash)->toBeNull()
        ->and($this->device->revoked_at->equalTo($this->time->subMinute()))->toBeTrue()
        ->and($other->refresh()->credential_hash)->not->toBeNull();
});

it('rejects a stale revocation after renewal, session replacement or scope loss', function () {
    $role = ($this->grant)(AccessPermission::RevokeTerminals);
    ($this->grant)(AccessPermission::ViewTerminals);
    $this->dashboardAs($this->employee, $this->restaurant);
    $review = fn () => ['confirmed' => true, 'revision' => $this->getJson($this->target.'/revocation')->assertOk()->json('revision')];
    $first = $review();
    $this->device->credential_hash = hash('sha256', random_bytes(32));
    $this->device->save();
    $this->deleteJson($this->target, $first)->assertConflict();
    $second = $review();
    $this->dashboardAs($this->employee, $this->restaurant)->deleteJson($this->target, $second)->assertConflict();
    $third = $review();
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $role);
    $this->deleteJson($this->target, $third)->assertForbidden();
    expect($this->device->refresh()->revoked_at)->toBeNull();
});

it('expires devices after thirty days without extending authorization on reads', function () {
    $this->time = $this->time->addDays(30)->subMicrosecond();
    $this->dashboardAs($this->owner, $this->restaurant)->getJson($this->url)->assertJsonPath('terminals.0.status', 'authorized');
    $this->time = $this->time->addMicrosecond();
    $this->getJson($this->target.'/revocation')->assertJsonPath('status', 'expired')->assertJsonMissingPath('revision');
    $this->time = $this->time->addDays(30);
    $this->dashboardAs($this->owner, $this->restaurant)->getJson($this->url)->assertJsonCount(0, 'terminals');
    $this->getJson($this->target.'/revocation')->assertNotFound();
});
