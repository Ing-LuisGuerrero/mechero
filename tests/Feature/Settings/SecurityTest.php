<?php

use App\Actions\Teams\CreateTeam;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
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

test('password can be updated', function () {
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
        ->assertRedirect(route('security.edit'));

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
        $this->employee = User::factory()->make();
        $this->employee->save();
        $this->restaurant = app(CreateTeam::class)->handle($this->employee, 'North restaurant');
        $this->otherRestaurant = app(CreateTeam::class)->handle($this->employee, 'South restaurant');
        $this->sessions = app(DashboardSessions::class);
        $this->laptop = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        $this->phone = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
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
        $this->access = fn (Team $restaurant, string $credential) => $this->sessions->withAccess(
            $restaurant, $credential, false, fn (User $actor) => $actor->id,
        );
    });

    it('requires current password and configured MFA even with an authenticated account and old confirmation', function (array $input, string $error) {
        $before = $this->employee->fresh();
        $this->actingAs($this->employee)->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('security.edit'))
            ->put(route('user-password.update'), array_replace($this->input, $input))
            ->assertSessionHasErrors($error)
            ->assertSessionMissing('_old_input.code')
            ->assertSessionMissing('_old_input.recovery_code');

        $current = $this->employee->fresh();
        expect($current->password)->toBe($before->password)
            ->and($current->employee_session_version)->toBe($before->employee_session_version)
            ->and($current->recoveryCodes())->toBe(['unused-recovery-code'])
            ->and(($this->access)($this->restaurant, $this->laptop))->toBe($this->employee->id)
            ->and(($this->access)($this->otherRestaurant, $this->phone))->toBe($this->employee->id);
    })->with([
        'missing MFA' => [[], 'code'],
        'invalid authenticator' => [['code' => 'invalid'], 'code'],
        'unknown recovery code' => [['recovery_code' => 'not-valid'], 'code'],
        'wrong password with valid recovery' => [['current_password' => 'incorrect', 'recovery_code' => 'unused-recovery-code'], 'current_password'],
        'mismatched new password with valid recovery' => [['password_confirmation' => 'different', 'recovery_code' => 'unused-recovery-code'], 'password'],
    ]);

    it('ends all of the employee Dashboard sessions across devices and restaurants after fresh password and MFA', function (string $factor) {
        $coworker = User::factory()->make();
        $coworker->save();
        $coworkerRestaurant = app(CreateTeam::class)->handle($coworker, 'Coworker restaurant');
        $coworkerCredential = $this->sessions->authenticateWithPassword($coworker->email, 'password');
        $pending = $this->sessions->beginPasswordLogin($this->employee->email, 'password');
        $proof = $factor === 'recovery'
            ? ['recovery_code' => 'unused-recovery-code']
            : ['code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')];

        $this->actingAs($this->employee)->from(route('security.edit'))
            ->put(route('user-password.update'), [...$this->input, ...$proof])
            ->assertSessionHasNoErrors()->assertRedirect(route('security.edit'));

        expect(Hash::check('new-password', $this->employee->fresh()->password))->toBeTrue();
        foreach ([$this->laptop, $this->phone] as $credential) {
            foreach ([$this->restaurant, $this->otherRestaurant] as $restaurant) {
                expect(fn () => ($this->access)($restaurant, $credential))->toThrow(AuthorizationException::class);
            }
            expect(fn () => $this->sessions->recordActivity($credential))->toThrow(AuthorizationException::class);
        }
        expect(fn () => $this->sessions->completeLogin($pending['attempt_id'], $pending['credential'], recoveryCode: 'unused-recovery-code'))
            ->toThrow(AuthorizationException::class);
        expect(($this->access)($coworkerRestaurant, $coworkerCredential))->toBe($coworker->id);
        $this->assertAuthenticatedAs($this->employee, 'web');
        if ($factor === 'recovery') {
            expect($this->employee->fresh()->recoveryCodes())->not->toContain('unused-recovery-code');
        }
    })->with(['authenticator', 'recovery']);

    it('allows fresh Dashboard entry after the password changes without reviving the old sessions', function () {
        $this->actingAs($this->employee)->put(route('user-password.update'), [
            ...$this->input, 'recovery_code' => 'unused-recovery-code',
        ])->assertSessionHasNoErrors();

        $fresh = $this->sessions->authenticateWithPassword(
            $this->employee->email, 'new-password',
            code: (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP'),
        );
        expect(($this->access)($this->restaurant, $fresh))->toBe($this->employee->id);
        expect(fn () => ($this->access)($this->restaurant, $this->laptop))->toThrow(AuthorizationException::class);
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

        $this->actingAs($this->employee)->put(route('user-password.update'), [
            ...$this->input, 'recovery_code' => 'unused-recovery-code',
        ])->assertServerError();

        expect(Hash::check('password', $this->employee->fresh()->password))->toBeTrue()
            ->and($this->employee->fresh()->recoveryCodes())->toBe(['unused-recovery-code'])
            ->and(($this->access)($this->restaurant, $this->laptop))->toBe($this->employee->id)
            ->and(($this->access)($this->otherRestaurant, $this->phone))->toBe($this->employee->id);
    });

    it('requires MFA that was enabled after the account guard resolved the user', function () {
        $stale = $this->employee->fresh();
        $stale->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        $this->actingAs($stale);

        $this->put(route('user-password.update'), $this->input)->assertSessionHasErrors('code');

        expect(Hash::check('password', $this->employee->fresh()->password))->toBeTrue();
    });
});
