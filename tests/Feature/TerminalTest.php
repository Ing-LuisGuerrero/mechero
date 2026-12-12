<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\AccessPermission;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Enums\TeamRole;
use App\Models\RoleSnapshot;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\RoleAdministration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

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
    $this->url = route('terminals.index', [$this->restaurant, $this->north->id]);
    $this->target = $this->url.'/'.$this->device->id;
    $this->employee = User::factory()->create();
    $this->restaurant->memberships()->create(['user_id' => $this->employee->id, 'role' => TeamRole::Member]);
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
});

it('lets a revoke-only administrator confirm one device even after closure and withdrawal', function () {
    ($this->grant)(AccessPermission::RevokeTerminals);
    $other = ($this->terminal)($this->north);
    $this->north->forceFill(['permanently_closed_at' => $this->time])->save();
    $this->restaurant->update(['withdrawn_at' => $this->time]);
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
