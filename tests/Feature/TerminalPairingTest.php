<?php

use App\Actions\Teams\CreateTeam;
use App\Http\Middleware\SelectBrowserMode;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\TerminalPairing;
use App\Services\TerminalSessions;
use Carbon\CarbonImmutable;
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
    $this->dashboardAs($this->owner, $this->restaurant)->withHeader('Origin', 'https://localhost');
    $this->url = "https://localhost/{$this->restaurant->slug}/branches/{$this->branch->id}/terminals";
    $this->pairing = app(TerminalPairing::class);
    $this->mode = bin2hex(random_bytes(32));
    $this->browser = hash('sha256', $this->mode);
    $this->proof = $this->pairing->start($this->browser)['proof'];
    $this->request = $this->pairing->pending($this->browser);
    $this->review = function () {
        $data = ['code' => $this->request['code'], 'name' => 'Front desk'];
        $revision = $this->postJson("$this->url/pair", $data)->assertOk()->assertJsonMissingPath('identifier')->json('revision');

        return $data + ['revision' => $revision, 'password' => 'password', 'confirmed' => true, 'identifier' => $this->request['identifier']];
    };
});

it('counts a denied pairing lookup even when Dashboard rolls back the review', function () {
    config(['terminal' => ['source' => 2, 'profile' => 1, 'pairing' => 3, 'screen' => 3, 'unlock' => 2]]);
    $data = ['code' => $this->request['code'], 'name' => 'Front desk'];
    $this->postJson("$this->url/pair", ['code' => 'xxxxxxxxxxxx'] + $data)->assertConflict();
    $this->postJson("$this->url/pair", $data)->assertTooManyRequests();
    $this->time = $this->time->addSecond();
    $this->postJson("$this->url/pair", $data)->assertOk();
});

it('requires a fresh terminal review if another branch takes the same display name', function () {
    $old = ($this->review)();
    $this->restaurant->createPendingBranch('market', 'North');
    $this->postJson("$this->url/confirm", $old)->assertConflict();
    $this->postJson("$this->url/pair", ['code' => $this->request['code'], 'name' => 'Front desk'])
        ->assertOk()->assertJsonPath('branch', 'North /north');
    $this->postJson("$this->url/confirm", ($this->review)())->assertOk();
    expect($this->pairing->pending($this->browser)['review']['branch'])->toBe('North /north');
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

it('allows terminal renewal while suspended but preserves the original deadline if the branch then closes', function () {
    $this->branch->update(['is_active' => true]);
    $index = "https://localhost/{$this->restaurant->slug}/establishment";
    $branches = $this->get($index)->assertOk()->inertiaProps('branches');
    $review = collect($branches)->sole('slug', 'north');
    $this->post("$index/branches/north/suspend", ['revision' => $review['suspensionRevision'], 'confirmed' => true])
        ->assertRedirect($index)->assertSessionHasNoErrors();

    $authorize = function (string $proof) {
        $this->request = $this->pairing->pending($this->browser);
        $data = ($this->review)();
        $this->postJson("$this->url/confirm", $data)->assertOk();
        $this->pairing->complete($this->browser, $data['code'], $data['revision'], $proof);
        $this->getJson($this->url)->assertOk()->assertJsonPath('terminals.0.status', 'authorized');
        expect(ServiceTerminal::sole()->expiresAt()->equalTo($this->time->addDays(30)))->toBeTrue()
            ->and(fn () => app(TerminalSessions::class)->screen($this->restaurant, $proof))->toThrow(HttpException::class);
    };
    $authorize($this->proof);
    $this->time = $this->time->addMinute();
    $authorize($this->pairing->start($this->browser)['proof']);
    $expiry = ServiceTerminal::sole()->expiresAt();
    $this->time = $this->time->addMinute();
    $this->closeBranch($this->restaurant, $this->branch);
    $this->pairing->start($this->browser);
    $this->postJson("$this->url/pair", ['code' => $this->pairing->pending($this->browser)['code'], 'name' => 'Front desk'])->assertNotFound();
    expect(ServiceTerminal::sole()->expiresAt())->toEqual($expiry);
});

it('rejects a pairing confirmed before the restaurant withdrew and returned', function () {
    $data = ($this->review)();
    $this->postJson("$this->url/confirm", $data)->assertOk();
    $this->withdrawRestaurant($this->restaurant);
    $this->postJson("$this->url/pair", ['code' => $data['code'], 'name' => 'Front desk'])->assertForbidden();
    $index = route('establishment.index', $this->restaurant);
    $revision = $this->get($index)->assertOk()->inertiaProps('availability.revision');
    $this->post("$index/reactivate", ['revision' => $revision, 'confirmed' => true, 'password' => 'password'])->assertSessionHasNoErrors();
    expect($this->restaurant->fresh()->withdrawn_at)->toBeNull()
        ->and(fn () => $this->pairing->complete($this->browser, $data['code'], $data['revision'], $this->proof))->toThrow(HttpException::class);
    $this->assertDatabaseEmpty('service_terminals');
});

it('rejects a pairing confirmed before a pending branch closed and reopened', function () {
    $data = ($this->review)();
    $this->postJson("$this->url/confirm", $data)->assertOk();
    $this->closeBranch($this->restaurant, $this->branch);
    $this->reopenBranch($this->restaurant, $this->branch);
    expect(fn () => $this->pairing->complete($this->browser, $data['code'], $data['revision'], $this->proof))->toThrow(HttpException::class);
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
    $attempt = fn ($browser) => $this->pairing->complete($browser, $data['code'], $data['revision'], $this->proof);
    expect(fn () => $attempt($other))->toThrow(HttpException::class);
    $attempt($this->browser);
    $this->assertDatabaseHas('service_terminals', ['branch_id' => $this->branch->id, 'name' => 'Front desk']);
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
        'sign-out' => $this->post('https://localhost/logout')->assertRedirect(),
        'the approving browser enters terminal mode' => $this->postJson('https://localhost/terminal/enter', ['confirmed' => true])->assertNoContent(),
        'renaming' => $this->branch->update(['name' => 'South']),
        'withdrawal' => $this->restaurant->update(['withdrawn_at' => $this->time]),
        'closure' => $this->closeBranch($this->restaurant, $this->branch),
    };
    expect(fn () => $this->pairing->complete($this->browser, $data['code'], $data['revision'], $this->proof))->toThrow($exception);
})->with([
    ['cancel', HttpException::class], ['expiry', HttpException::class], ['confirmation expiry', HttpException::class],
    ['renaming', HttpException::class], ['withdrawal', HttpException::class], ['closure', ModelNotFoundException::class], ['sign-out', HttpException::class],
    ['the approving browser enters terminal mode', HttpException::class],
]);

it('keeps an approval made in another browser when the same owner enters terminal mode', function () {
    $other = ($this->review)();
    $this->postJson("$this->url/confirm", $other)->assertOk();

    $this->dashboardAs($this->owner, $this->restaurant)->withHeader('Origin', 'https://localhost');
    $screen = hash('sha256', 'second screen');
    $this->pairing->start($screen);
    $this->request = $this->pairing->pending($screen);
    $this->postJson("$this->url/confirm", ($this->review)())->assertOk();
    $this->postJson('https://localhost/terminal/enter', ['confirmed' => true])->assertNoContent();

    expect($this->pairing->pending($screen))->toBeNull();
    $this->pairing->complete($this->browser, $other['code'], $other['revision'], $this->proof);
    expect(ServiceTerminal::sole()->browser_hash)->toBe($this->browser);
});

it('keeps a signed-out session closed until its last reviewed pairing expires', function () {
    $earlier = ($this->review)();
    // Sign-out read the clock before another tab reviewed a later request, but acquired the lock last.
    $started = $this->time;
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturn($started);
    $signOut = $this->app->makeWith(TerminalPairing::class, ['clock' => $clock]);

    $this->time = $started->addSeconds(30);
    $screen = hash('sha256', 'second screen');
    $this->pairing->start($screen);
    $this->request = $this->pairing->pending($screen);
    $later = ($this->review)();
    $this->postJson("$this->url/confirm", $earlier)->assertOk();
    $signOut->endApprovalSession(session()->getId());

    $this->time = $started->addMinutes(5);
    $this->artisan('employees:prune')->assertSuccessful();
    expect($this->pairing->pending($screen)['code'])->toBe($later['code']);
    // Both requests already authenticated with the old session before sign-out.
    $this->postJson("$this->url/confirm", $later)->assertConflict();
    $this->postJson("$this->url/pair", ['code' => $later['code'], 'name' => $later['name']])->assertConflict();
    expect($this->pairing->pending($screen)['review'])->toBeNull();

    $this->time = $this->time->addSeconds(30);
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('terminal_approval_sessions');
});

it('keeps the sign-out marker for five full minutes when the reviewed pairing expires first', function () {
    ($this->review)();
    $sessionHash = hash('sha256', session()->getId());
    $this->time = $this->time->addSeconds(30);
    $deadline = $this->time->addMinutes(5);
    $this->postJson('https://localhost/terminal/enter', ['confirmed' => true])->assertNoContent();

    $this->time = $deadline->subMicrosecond();
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('terminal_pairings');
    $this->assertDatabaseHas('terminal_approval_sessions', [
        'session_hash' => $sessionHash, 'signed_out' => true, 'expires_at' => $deadline->format('Y-m-d H:i:s.u'),
    ]);

    $this->time = $deadline;
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('terminal_approval_sessions');
});

it('requires revocation to leave until the exact expiry even without the device cookie', function () {
    $data = ($this->review)();
    $this->postJson("$this->url/confirm", $data)->assertOk();
    $this->pairing->complete($this->browser, $data['code'], $data['revision'], $this->proof);
    $this->time = $this->time->addDays(30)->subMicrosecond();
    $renewal = $this->pairing->start($this->browser);
    $other = hash('sha256', 'other');
    $this->pairing->start($other);
    $this->withCookie(SelectBrowserMode::COOKIE, $this->mode);
    $leave = fn () => $this->postJson('https://localhost/terminal/leave', ['confirmed' => true]);

    $leave()->assertConflict()->assertExactJson(['message' => 'Terminal request denied.'])->assertCookieMissing(SelectBrowserMode::COOKIE);
    $this->assertAuthenticatedAs($this->owner);
    expect($this->pairing->pending($this->browser)['code'])->toBe($renewal['code']);

    $this->time = $this->time->addMicrosecond();
    $leave()->assertNoContent()->assertCookieExpired(SelectBrowserMode::COOKIE);
    expect($this->pairing->pending($this->browser))->toBeNull()->and($this->pairing->pending($other))->not->toBeNull();
    $this->assertDatabaseHas('service_terminals', ['browser_hash' => $this->browser, 'credential_hash' => hash('sha256', $this->proof), 'revoked_at' => null]);
});

it('rotates only on committed renewal, never resurrects revoked access and requires fresh pairing to move', function () {
    $approve = function () {
        $this->request = $this->pairing->pending($this->browser);
        $data = ($this->review)();
        $this->postJson("$this->url/confirm", $data)->assertOk();

        return fn ($proof) => $this->pairing->complete($this->browser, $data['code'], $data['revision'], $proof);
    };
    $approve()($this->proof);
    $original = ServiceTerminal::sole();
    $this->time = $this->time->addMinutes(7);
    $stage = $this->pairing->start($this->browser);
    $south = $this->restaurant->branches()->create(['name' => 'South', 'slug' => 'south']);
    $destination = str_replace("/{$this->branch->id}/terminals", "/{$south->id}/terminals", $this->url);
    $this->postJson($destination.'/pair', ['code' => $stage['code'], 'name' => 'South'])->assertConflict();
    $renew = $approve();
    expect(fn () => $renew($this->proof))->toThrow(HttpException::class)
        ->and($original->fresh()->expiresAt()->equalTo($original->expiresAt()))->toBeTrue()
        ->and($original->fresh()->credential_hash)->toBe(hash('sha256', $this->proof));
    $renew($stage['proof']);
    $deadline = $this->time->addDays(30);
    $this->time = $this->time->addMinute();
    expect(fn () => $renew($stage['proof']))->toThrow(HttpException::class)
        ->and(ServiceTerminal::sole()->expiresAt()->equalTo($deadline))->toBeTrue()
        ->and($original->fresh()->credential_hash)->toBe(hash('sha256', $stage['proof']));
    $next = $this->pairing->start($this->browser);
    $renew = $approve();
    $target = $this->url.'/'.$original->id;
    $revision = $this->getJson($target.'/revocation')->assertOk()->json('revision');
    $this->deleteJson($target, ['confirmed' => true, 'revision' => $revision])->assertOk();
    expect(fn () => $renew($next['proof']))->toThrow(HttpException::class);
    $this->pairing->cancel($this->browser, $next['code']);
    $this->url = $destination;
    $fresh = $this->pairing->start($this->browser);
    $move = $approve();
    expect(fn () => $move($next['proof']))->toThrow(HttpException::class)->and(ServiceTerminal::sole()->credential_hash)->toBeNull();
    $move($fresh['proof']);
    expect($original->fresh()->status($this->time))->toBe('revoked')
        ->and(ServiceTerminal::whereNotNull('credential_hash')->sole()->branch_id)->toBe($south->id);
});
