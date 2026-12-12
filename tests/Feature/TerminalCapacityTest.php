<?php

use App\Actions\Teams\CreateTeam;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\ServicePinStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['auth.service_pin_keys' => base64_encode(random_bytes(32)),
        'terminal' => ['source' => 1, 'profile' => 2, 'pairing' => 4, 'screen' => 3, 'unlock' => 1]]);
    $this->time = CarbonImmutable::parse('2026-12-31 23:59:59.999999', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->url = 'https://localhost/terminal';
    $this->withCredentials()->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf']);
    $this->restaurant = app(CreateTeam::class)->handle(User::factory()->create(), 'Cafe');
    $branch = $this->restaurant->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $this->device = function () use ($branch) {
        $browser = bin2hex(random_bytes(32));
        $proof = bin2hex(random_bytes(32));
        ServiceTerminal::forceCreate(['branch_id' => $branch->id, 'name' => 'Counter', 'authorized_at' => $this->time, 'generation' => 'demo',
            'browser_hash' => hash('sha256', $browser), 'credential_hash' => hash('sha256', $proof)]);
        $this->withCookies(['__Host-mechero_terminal_mode' => $browser, '__Host-mechero_device_demo' => $proof]);
    };
});

it('limits unpaired traffic without treating authorized terminals on a shared network as one employee', function () {
    $this->withCookie('__Host-mechero_terminal_mode', bin2hex(random_bytes(32)));
    $this->getJson("$this->url/pairing")->assertOk();
    $this->withCookie('__Host-mechero_terminal_mode', bin2hex(random_bytes(32)));
    $this->getJson("$this->url/pairing")->assertTooManyRequests()->assertHeader('Retry-After', '1');
    ($this->device)();
    $this->getJson("$this->url/screen")->assertOk();
    $this->getJson("$this->url/screen")->assertOk();
    $this->getJson("$this->url/screen")->assertTooManyRequests();
    ($this->device)();
    $this->getJson("$this->url/screen")->assertOk();
    $this->getJson("$this->url/screen")->assertTooManyRequests();
    $this->time = $this->time->addMicrosecond();
    $this->getJson("$this->url/screen")->assertOk();
    $this->artisan('employees:prune')->assertSuccessful();
    expect(DB::table('terminal_request_budgets')->count())->toBe(2);
});

it('does not verify a PIN or change existing failures during overload and keeps lock available', function () {
    $member = $this->restaurant->memberships()->sole();
    app(ServicePinStore::class)->replace($member, '047293');
    ($this->device)();
    $selection = $this->getJson("$this->url/screen")->json('names.0.selection');
    $this->postJson("$this->url/unlock", ['selection' => $selection, 'service_pin' => '731905'])->assertUnprocessable();
    ($this->device)();
    $data = ['selection' => $this->getJson("$this->url/screen")->json('names.0.selection'), 'service_pin' => '047293'];
    $this->postJson("$this->url/unlock", $data)->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['message' => 'Terminal request denied.']);
    $this->assertDatabaseEmpty('terminal_employee_sessions');
    $this->assertDatabaseHas('service_pin_retries', ['membership_id' => $member->id, 'failures' => 1]);
    $this->time = $this->time->addSecond();
    $this->postJson("$this->url/unlock", $data)->assertNoContent();
    $this->assertDatabaseEmpty('service_pin_retries');
    $screen = $this->getJson("$this->url/screen")->json('actor.screen');
    config(['terminal.unlock' => null]);
    $this->getJson("$this->url/screen")->assertServiceUnavailable();
    $this->postJson("$this->url/lock", ['screen' => $screen])->assertNoContent();
    $this->assertDatabaseEmpty('terminal_employee_sessions');
});

it('keeps terminal entry closed outside local development and tests until limits are configured', function () {
    $this->app['env'] = 'production';
    config(['terminal' => array_fill_keys(array_keys(config('terminal')), null)]);
    $this->postJson("$this->url/enter", ['confirmed' => true])->assertServiceUnavailable();
    ($this->device)();
    $this->getJson("$this->url/screen")->assertServiceUnavailable();
    $this->assertDatabaseEmpty('terminal_request_budgets');
});
