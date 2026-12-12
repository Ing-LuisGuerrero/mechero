<?php

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\TerminalPairing;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-31 23:59:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Casa');
    $this->branch = $this->restaurant->branches()->create(['name' => 'North', 'slug' => 'north']);
    $this->credential = app(DashboardSessions::class)->authenticateWithPassword($this->owner->email, 'password');
    $this->withCredentials()->withCookie('__Host-mechero_dashboard', $this->credential)->withSession(['_token' => 'csrf'])
        ->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf', 'X-Dashboard-Context' => hash_hmac('sha256', (string) $this->restaurant->id, $this->credential)]);
    $this->url = "https://localhost/{$this->restaurant->slug}/branches/{$this->branch->id}/terminals";
    $this->pairing = app(TerminalPairing::class);
    $this->browser = hash('sha256', 'original');
    $this->pairing->start($this->browser);
    $this->request = $this->pairing->pending($this->browser);
    $this->review = function () {
        $data = ['code' => $this->request['code'], 'name' => 'Front desk'];
        $revision = $this->postJson("$this->url/pair", $data)->assertOk()->assertJsonMissingPath('identifier')->json('revision');

        return $data + ['revision' => $revision, 'password' => 'password', 'confirmed' => true, 'identifier' => $this->request['identifier']];
    };
});

it('requires a matching screen and fresh account verification even for the owner preparing an inactive branch', function () {
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['single-use']))])->save();
    $data = ($this->review)();
    $confirm = fn ($changes) => $this->postJson("$this->url/confirm", $changes + $data);
    $confirm(['name' => 'Side door'])->assertConflict();
    $confirm(['identifier' => '000000'])->assertConflict();
    $confirm(['password' => 'wrong', 'recovery_code' => 'single-use'])->assertUnprocessable();
    $confirm([])->assertUnprocessable();
    $confirm(['recovery_code' => 'single-use'])->assertOk();
    $confirm(['recovery_code' => 'single-use'])->assertConflict();
    expect($this->owner->fresh()->recoveryCodes())->not->toContain('single-use');
    $this->assertDatabaseEmpty('service_terminals');
});

it('binds a single use to the original screen and never extends the deadline on a second start', function () {
    $other = hash('sha256', 'other');
    $this->pairing->start($other);
    $this->time = $this->time->addMinute();
    $this->pairing->start($this->browser);
    $data = ($this->review)();
    $this->postJson("$this->url/confirm", $data)->assertOk();
    $this->time = $this->time->addMinutes(4)->subMicrosecond();
    $attempt = fn ($browser) => $this->pairing->complete($browser, $data['code'], $data['revision'], function ($branch, $name) {
        expect($branch->id)->toBe($this->branch->id)->and($name)->toBe('Front desk');
    });
    expect(fn () => $attempt($other))->toThrow(HttpException::class);
    $attempt($this->browser);
    expect(fn () => $attempt($this->browser))->toThrow(HttpException::class);
    expect($this->pairing->pending($other))->not->toBeNull();
    $this->time = $this->time->addMicrosecond();
    expect($this->pairing->pending($other))->toBeNull();
});

it('does not authorize a terminal after :dataset', function (string $change, string $exception) {
    $data = ($this->review)();
    $this->postJson("$this->url/confirm", $data)->assertOk();
    match ($change) {
        'cancel' => $this->pairing->cancel($this->browser, $data['code']),
        'expiry' => $this->time = $this->time->addMinutes(5),
        'confirmation expiry' => DB::table('terminal_pairings')->update(['confirmed_until' => $this->time->format('Y-m-d H:i:s.u')]),
        'sign-out' => app(DashboardSessions::class)->end($this->credential),
        'renaming' => $this->branch->update(['name' => 'South']),
        'withdrawal' => $this->restaurant->update(['withdrawn_at' => $this->time]),
        'closure' => $this->branch->forceFill(['permanently_closed_at' => $this->time])->save(),
    };
    expect(fn () => $this->pairing->complete($this->browser, $data['code'], $data['revision'], fn () => throw new LogicException))->toThrow($exception);
})->with([
    ['cancel', HttpException::class], ['expiry', HttpException::class], ['confirmation expiry', HttpException::class],
    ['renaming', HttpException::class], ['withdrawal', HttpException::class], ['closure', ModelNotFoundException::class], ['sign-out', AuthorizationException::class],
]);
