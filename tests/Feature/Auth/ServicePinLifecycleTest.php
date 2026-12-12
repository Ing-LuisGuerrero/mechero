<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\EmployeeInvitations;
use App\Services\RoleAdministration;
use App\Services\ServicePinRetries;
use App\Services\ServicePinStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['auth.service_pin_keys' => base64_encode(random_bytes(32))]);
    $this->owner = User::factory()->create();
    $this->user = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'North');
    $this->branch = $this->restaurant->branches()->create(['name' => 'One', 'slug' => 'one', 'is_active' => true]);
    $this->member = $this->restaurant->memberships()->create(['user_id' => $this->user->id]);
    $this->other = app(CreateTeam::class)->handle($this->user, 'South')->memberships()->sole();
    $this->roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($this->restaurant->id, 'Service', RoleTemplate::ServiceAccess, PermissionScope::AllBranches, []);
    $this->role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->restaurant, $this->owner, $this->user, $this->role);
    $this->pins = app(ServicePinStore::class);
    $this->pins->replace($this->member, '047293');
    $this->pins->replace($this->other, '047293');
    $this->attempt = fn () => app(ServicePinRetries::class)->attempt($this->restaurant, $this->branch, $this->user,
        fn () => $this->pins->verify($this->member, '047293'));
});

it('invalidates all and only the account’s PINs on completed reset even while inactive', function () {
    $coworker = $this->restaurant->memberships()->where('user_id', $this->owner->id)->sole();
    $this->pins->replace($coworker, '047293');
    app(ServicePinRetries::class)->attempt($this->restaurant, $this->branch, $this->user, fn () => false);
    $this->member->update(['status' => EmploymentStatus::Inactive]);
    $data = ['email' => $this->user->email, 'password' => 'new-password', 'password_confirmation' => 'new-password',
        'token' => Password::createToken($this->user)];
    $this->post(route('password.update'), [...$data, 'token' => 'incorrect'])->assertSessionHasErrors('email');
    expect(DB::table('service_pins')->where('invalidated', true)->count())->toBe(0);
    $this->post(route('password.update'), $data)->assertSessionHasNoErrors();
    $this->member->update(['status' => EmploymentStatus::Active]);
    expect(DB::table('service_pin_retries')->sole()->failures)->toBe(1);
    expect(($this->attempt)())->toBeFalse()
        ->and($this->pins->verify($this->other, '047293'))->toBeFalse()
        ->and($this->pins->verify($coworker, '047293'))->toBeTrue()
        ->and(fn () => $this->pins->replace($this->member, '047293'))->toThrow(DomainException::class);
});

it('preserves a valid PIN through password change, temporary absence and restored permission', function () {
    $this->actingAs($this->user)->put(route('user-password.update'), ['current_password' => 'password',
        'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertSessionHasNoErrors();
    $this->member->update(['status' => EmploymentStatus::Inactive]);
    expect(($this->attempt)())->toBeFalse();
    $this->member->update(['status' => EmploymentStatus::Active]);
    $this->roles->remove($this->restaurant, $this->owner, $this->user, $this->role);
    expect(($this->attempt)())->toBeFalse();
    $this->roles->assign($this->restaurant, $this->owner, $this->user, $this->role);
    expect(($this->attempt)())->toBeTrue();
});

it('erases departure history without losing the previous PIN comparison or changing another restaurant', function () {
    $url = route('teams.leave', $this->restaurant);
    $review = $this->actingAs($this->user)->get($url)->inertiaProps('employee');
    $this->withCookie(config('session.cookie'), session()->getId())->delete($url, $review + ['confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturn(app(DatabaseClock::class)->now()->addYears(2));
    $this->app->instance(DatabaseClock::class, $clock);
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('employment_changes');
    $this->assertDatabaseEmpty('departure_owner_notices');
    expect($this->pins->verify($this->other, '047293'))->toBeTrue()
        ->and($this->pins->verify($this->member, '047293'))->toBeFalse()
        ->and(fn () => $this->pins->replace($this->member, '047293'))->toThrow(DomainException::class);
});

it('requires a different PIN after :dataset and rehire without restarting a pause', function (bool $leaving) {
    for ($i = 0; $i < 5; $i++) {
        app(ServicePinRetries::class)->attempt($this->restaurant, $this->branch, $this->user, fn () => false);
    }
    $pause = DB::table('service_pin_retries')->sole();
    if ($leaving) {
        $url = route('teams.leave', $this->restaurant);
        $review = $this->actingAs($this->user)->get($url)->inertiaProps('employee');
        $this->withCookie(config('session.cookie'), session()->getId())->delete($url, $review + ['confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    } else {
        $url = route('termination.review', [$this->restaurant, $this->member->id]);
        $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('employee');
        $this->post($url, $review + ['confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    }
    $offers = app(EmployeeInvitations::class);
    $id = $offers->issue($this->restaurant, $this->owner, $this->user->email, $this->role->id, (string) Str::uuid());
    $review = $offers->review($this->restaurant, $this->user, $id);
    $offers->respond($this->restaurant, $this->user, $id, $review['revision'], accept: true);
    expect($this->pins->verify($this->member, '047293'))->toBeFalse()
        ->and($this->pins->verify($this->other, '047293'))->toBeTrue()
        ->and(fn () => $this->pins->replace($this->member, '047293'))->toThrow(DomainException::class);
    $this->pins->replace($this->member, '984230');
    expect(DB::table('service_pin_retries')->sole())->toEqual($pause);
})->with(['departure' => true, 'termination' => false]);
