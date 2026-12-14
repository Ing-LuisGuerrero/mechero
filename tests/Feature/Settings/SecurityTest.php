<?php

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;

test('security page is displayed', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('canManagePasskeys', true)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', true)
            ->where('twoFactorEnabled', false),
        );
});

test('security page requires password confirmation when enabled', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    $user = User::factory()->create();

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $response = $this->actingAs($user)
        ->get(route('security.edit'));

    $response->assertRedirect(route('password.confirm'));
});

test('security page renders without two factor when feature is disabled', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('canManagePasskeys', false)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', false)
            ->where('twoFactorEnabled', false)
            ->missing('requiresConfirmation'),
        );
});

it('signs out the account after a password change even without two-factor authentication', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirectToRoute('login');

    $this->assertGuest('web');
    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));
});

describe('employee sessions after a password change', function () {
    beforeEach(function () {
        $this->employee = User::factory()->create();
        $this->restaurant = app(CreateTeam::class)->handle($this->employee, 'North restaurant');
        $this->otherRestaurant = app(CreateTeam::class)->handle($this->employee, 'South restaurant');
        config(['auth.allow_insecure_dashboard' => true]);
        $login = ['email' => $this->employee->email, 'password' => 'password'];
        $this->post(route('login.store'), $login)->assertRedirect();
        $this->phone = session()->getId();
        $this->withCookie(config('session.cookie'), $this->phone)->get(route('dashboard', $this->otherRestaurant))->assertOk();
        app()->forgetScopedInstances();
        session()->flush();
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), Str::random(40))->post(route('login.store'), $login)->assertRedirect();
        $this->assertAuthenticatedAs($this->employee, 'web');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->employee->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['unused-recovery-code'])),
        ])->save();
        $this->input = [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ];
        $this->visitPhone = function () {
            app()->forgetScopedInstances();
            session()->flush();
            Auth::forgetGuards();

            return $this->withCredentials()->withCookie(config('session.cookie'), $this->phone)
                ->getJson(route('dashboard', $this->otherRestaurant));
        };
    });

    it('requires current password and configured MFA even with an authenticated account and old confirmation', function (array $input, string $error) {
        $before = $this->employee->fresh();
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('security.edit'))
            ->put(route('user-password.update'), array_replace($this->input, $input))
            ->assertSessionHasErrors($error)
            ->assertSessionMissing('_old_input.code')
            ->assertSessionMissing('_old_input.recovery_code');

        $current = $this->employee->fresh();
        expect($current->password)->toBe($before->password)
            ->and($current->employee_session_version)->toBe($before->employee_session_version)
            ->and($current->recoveryCodes())->toBe(['unused-recovery-code']);
        $this->get(route('dashboard', $this->restaurant))->assertOk();
        ($this->visitPhone)()->assertOk();
        $this->assertAuthenticatedAs($this->employee, 'web');
    })->with([
        'missing MFA' => [[], 'code'],
        'invalid authenticator' => [['code' => 'invalid'], 'code'],
        'unknown recovery code' => [['recovery_code' => 'not-valid'], 'code'],
        'wrong password with valid recovery' => [['current_password' => 'incorrect', 'recovery_code' => 'unused-recovery-code'], 'current_password'],
        'mismatched new password with valid recovery' => [['password_confirmation' => 'different', 'recovery_code' => 'unused-recovery-code'], 'password'],
    ]);

    it('signs out both browsers when the employee changes their password with :dataset', function (string $factor) {
        $proof = $factor === 'recovery'
            ? ['recovery_code' => 'unused-recovery-code']
            : ['code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')];

        $browser = session()->getId();
        $this->withSession(['auth.password_confirmed_at' => time()])->from(route('security.edit'))
            ->put(route('user-password.update'), [...$this->input, ...$proof])
            ->assertSessionHasNoErrors()->assertSessionMissing('auth.password_confirmed_at')
            ->assertRedirectToRoute('login');

        $this->assertGuest('web');
        expect(Hash::check('new-password', $this->employee->fresh()->password))->toBeTrue();
        foreach ([$browser, session()->getId()] as $cookie) {
            session()->flush();
            Auth::forgetGuards();
            $this->withCookie(config('session.cookie'), $cookie)->get(route('profile.edit'))->assertRedirectToRoute('login');
            $this->get(route('dashboard', $this->restaurant))->assertRedirectToRoute('login', [
                'dashboard' => 1, 'restaurant' => $this->restaurant->slug,
            ]);
        }
        ($this->visitPhone)()->assertUnauthorized();
        $this->assertGuest('web');
        if ($factor === 'recovery') {
            expect($this->employee->fresh()->recoveryCodes())->not->toContain('unused-recovery-code');
        }
    })->with(['an authenticator code' => 'authenticator', 'a recovery code' => 'recovery']);

    it('requires the new password and fresh MFA for one sign-in to Settings and Dashboard', function () {
        $this->put(route('user-password.update'), [
            ...$this->input, 'recovery_code' => 'unused-recovery-code',
        ])->assertSessionHasNoErrors();

        $this->withCookie(config('session.cookie'), session()->getId())
            ->post(route('login.store'), ['email' => $this->employee->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');
        $this->post(route('login.store'), ['email' => $this->employee->email, 'password' => 'new-password'])
            ->assertRedirectToRoute('two-factor.login');
        $this->assertGuest('web');
        $this->post(route('two-factor.login.store'), [
            'attempt' => session('login.attempt'), 'code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP'),
        ])->assertRedirectToRoute('teams.index');
        $this->assertAuthenticatedAs($this->employee, 'web');

        $this->withCookie(config('session.cookie'), session()->getId());
        foreach ([route('profile.edit'), route('dashboard', $this->restaurant)] as $url) {
            app()->forgetScopedInstances();
            session()->flush();
            Auth::forgetGuards();
            $this->get($url)->assertOk();
            $this->assertAuthenticatedAs($this->employee, 'web');
        }

        ($this->visitPhone)()->assertUnauthorized();
        $this->assertGuest('web');
    });

    it('checks the persisted password rather than a stale authenticated account model', function () {
        $this->actingAs($this->employee);
        User::query()->whereKey($this->employee->id)->update(['password' => Hash::make('replacement-password')]);

        $this->put(route('user-password.update'), [...$this->input, 'recovery_code' => 'unused-recovery-code'])
            ->assertSessionHasErrors('current_password');

        expect(Hash::check('replacement-password', $this->employee->fresh()->password))->toBeTrue()
            ->and($this->employee->fresh()->recoveryCodes())->toBe(['unused-recovery-code']);
    });

    it('preserves the recovery code and employee sessions if saving the new password fails', function () {
        User::updating(function (User $user): void {
            if ($user->isDirty('password')) {
                throw new RuntimeException('Password storage failed.');
            }
        });

        $this->put(route('user-password.update'), [
            ...$this->input, 'recovery_code' => 'unused-recovery-code',
        ])->assertServerError();

        expect(Hash::check('password', $this->employee->fresh()->password))->toBeTrue()
            ->and($this->employee->fresh()->recoveryCodes())->toBe(['unused-recovery-code']);
        $this->get(route('dashboard', $this->restaurant))->assertOk();
        ($this->visitPhone)()->assertOk();
        $this->assertAuthenticatedAs($this->employee, 'web');
    });

    it('requires MFA that was enabled after the account guard resolved the user', function () {
        $stale = $this->employee->fresh();
        $stale->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        $this->actingAs($stale);

        $this->put(route('user-password.update'), $this->input)->assertSessionHasErrors('code');

        expect(Hash::check('password', $this->employee->fresh()->password))->toBeTrue();
    });
});
