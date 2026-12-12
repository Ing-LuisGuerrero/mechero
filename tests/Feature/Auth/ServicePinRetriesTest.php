<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Enums\TeamRole;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\RoleAdministration;
use App\Services\ServicePinRetries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-31 23:59:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->retries = app(ServicePinRetries::class);
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'North');
    $this->other = app(CreateTeam::class)->handle($this->owner, 'South');
    $this->first = $this->restaurant->branches()->create(['name' => 'One', 'slug' => 'one', 'is_active' => true]);
    $this->second = $this->restaurant->branches()->create(['name' => 'Two', 'slug' => 'two', 'is_active' => true]);
    $this->foreign = $this->other->branches()->create(['name' => 'Three', 'slug' => 'three', 'is_active' => true]);
    $this->employee = User::factory()->create();
    $this->restaurant->memberships()->create(['user_id' => $this->employee->id, 'role' => TeamRole::Member]);
    $this->roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($this->restaurant->id, 'Service', RoleTemplate::ServiceAccess, PermissionScope::AllBranches, []);
    $this->role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->role);
});

it('shares the fifth failure across branches and starts fresh at the exact pause deadline', function () {
    foreach ([$this->first, $this->second, $this->first, $this->second, $this->first] as $branch) {
        expect($this->retries->attempt($this->restaurant, $branch, $this->owner, fn () => false))->toBeFalse();
    }
    $this->time = $this->time->addMinutes(5)->subMicrosecond();
    expect($this->retries->attempt($this->restaurant, $this->second, $this->owner, fn () => throw new LogicException))->toBeFalse()
        ->and($this->retries->attempt($this->restaurant, $this->first, $this->employee, fn () => true))->toBeTrue()
        ->and($this->retries->attempt($this->other, $this->foreign, $this->owner, fn () => true))->toBeTrue();
    $this->time = $this->time->addMicrosecond();
    expect($this->retries->attempt($this->restaurant, $this->first, $this->owner, fn () => false))->toBeFalse()
        ->and(DB::table('service_pin_retries')->sole()->failures)->toBe(1)
        ->and($this->retries->attempt($this->restaurant, $this->second, $this->owner, fn () => true))->toBeTrue();
    $this->assertDatabaseEmpty('service_pin_retries');
});

it('preserves four failures across permission loss and resets them only on successful verification', function () {
    for ($i = 0; $i < 4; $i++) {
        $this->retries->attempt($this->restaurant, $this->first, $this->employee, fn () => false);
    }
    $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->role);
    expect($this->retries->attempt($this->restaurant, $this->first, $this->employee, fn () => throw new LogicException))->toBeFalse();
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->role);
    expect($this->retries->attempt($this->restaurant, $this->foreign, $this->employee, fn () => throw new LogicException))->toBeFalse()
        ->and(DB::table('service_pin_retries')->sole()->failures)->toBe(4)
        ->and($this->retries->attempt($this->restaurant, $this->second, $this->employee, fn () => true))->toBeTrue();
    $this->assertDatabaseEmpty('service_pin_retries');
});
