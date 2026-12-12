<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\RoleAdministration;
use App\Services\ServicePinStore;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['auth.service_pin_keys' => base64_encode(random_bytes(32))]);
    $this->owner = User::factory()->create();
    $this->employee = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Casa Norte');
    $this->branch = $this->restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => false]);
    $this->member = $this->restaurant->memberships()->create(['user_id' => $this->employee->id]);
    $this->roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($this->restaurant->id, 'Service', RoleTemplate::ServiceAccess, PermissionScope::AllBranches, []);
    $this->role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->role);
    $this->url = route('service-pin.edit', $this->restaurant);
    $this->actingAs($this->employee)->from($this->url);
    $this->review = function (string $pin = '047293') {
        $review = $this->get($this->url)->assertOk()->inertiaProps('review');
        $this->withCookie(config('session.cookie'), session()->getId());

        return $review + ['password' => 'password', 'service_pin' => $pin, 'service_pin_confirmation' => $pin];
    };
});

it('lets a Service-only employee set and replace a PIN before opening and sends one private notice per change', function () {
    $data = ($this->review)();
    expect($data['replacing'])->toBeFalse();
    $this->put($this->url, $data)->assertSessionHasNoErrors()->assertRedirectToRoute('teams.index');
    $this->put($this->url, $data)->assertSessionHasErrors('service_pin');
    $next = ($this->review)('806241');
    expect($next['replacing'])->toBeTrue();
    $this->put($this->url, $next)->assertSessionHasNoErrors();
    $pins = app(ServicePinStore::class);
    expect($pins->verify($this->member, '047293'))->toBeFalse()->and($pins->verify($this->member, '806241'))->toBeTrue();
    $this->assertDatabaseCount('service_pin_notices', 2);
    $this->employee->update(['email' => 'current@example.test']);
    $this->artisan('employees:deliver')->assertSuccessful();
    $this->artisan('employees:deliver')->assertSuccessful();
    $messages = Mail::mailer()->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    foreach (['set', 'replaced'] as $i => $event) {
        $mail = $messages[$i]->getOriginalMessage();
        expect($mail->getTextBody())->toBe("Your Service PIN at Casa Norte was {$event}.")
            ->and($mail->getTo()[0]->getAddress())->toBe('current@example.test');
    }
});

it('keeps the new PIN and schedules only the notice for retry when delivery fails', function () {
    $this->put($this->url, ($this->review)())->assertSessionHasNoErrors();
    Event::listen(MessageSending::class, fn () => false);
    $this->artisan('employees:deliver')->assertFailed();
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(app(ServicePinStore::class)->verify($this->member, '047293'))->toBeTrue();
    $this->assertDatabaseCount('service_pin_notices', 1);
    $this->assertDatabaseHas('service_pin_notices', ['event' => 'set', 'attempts' => 1]);
    $this->assertDatabaseMissing('service_pin_notices', ['deliver_at' => null]);
});

it('refuses a previously eligible PIN change after :dataset', function (string $change) {
    $data = ($this->review)();
    match ($change) {
        'withdrawal' => $this->restaurant->forceFill(['withdrawn_at' => now()])->save(),
        'closure' => $this->branch->forceFill(['permanently_closed_at' => now()])->save(),
        'deactivation' => $this->member->update(['status' => EmploymentStatus::Inactive]),
        'role loss' => $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->role),
    };
    $this->put($this->url, $data)->assertForbidden();
    $this->get($this->url)->assertForbidden();
    $this->assertDatabaseEmpty('service_pins');
})->with(['withdrawal', 'closure', 'deactivation', 'role loss']);

it('requires fresh password and MFA and restores the recovery code if replacement fails', function () {
    $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['once']))])->save();
    app(ServicePinStore::class)->replace($this->member, '047293');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $data = ($this->review)();
    $this->put($this->url, $data)->assertSessionHasErrors('password');
    $data['recovery_code'] = 'once';
    $this->put($this->url, [...$data, 'password' => 'incorrect'])->assertSessionHasErrors('password');
    $this->put($this->url, $data)->assertSessionHasErrors('service_pin')->assertSessionMissing('_old_input');
    expect($this->employee->fresh()->recoveryCodes())->toBe(['once']);
    $this->put($this->url, ($this->review)('864205') + ['recovery_code' => 'once'])->assertSessionHasNoErrors();
    expect($this->employee->fresh()->recoveryCodes())->not->toContain('once');
});

it('rolls back the PIN and notice at the five-minute confirmation deadline', function () {
    $data = ($this->review)();
    $start = CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturn($start, $start, $start->addMinutes(5));
    $this->app->instance(DatabaseClock::class, $clock);
    $this->put($this->url, $data)->assertSessionHasErrors('service_pin');
    $this->assertDatabaseEmpty('service_pins');
    $this->assertDatabaseEmpty('service_pin_notices');
});

it('keeps a PIN review bound to the original session and restaurant', function () {
    $data = ($this->review)();
    $other = app(CreateTeam::class)->handle($this->employee, 'South');
    $other->branches()->create(['name' => 'South', 'slug' => 'south']);
    $this->put(route('service-pin.update', $other), $data)->assertSessionHasErrors('service_pin');
    $this->withCookie(config('session.cookie'), Str::random(40))->put($this->url, $data)->assertSessionHasErrors('service_pin');
    $this->assertDatabaseEmpty('service_pins');
});
