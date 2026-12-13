<?php

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset as PasswordResetEvent;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

it('invalidates an existing web session only after a password reset completes', function (string $path) {
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user, 'web');
    $browser = session()->getId();
    $url = 'https://localhost/'.$path;
    session()->flush();
    Auth::forgetGuards();

    Notification::fake();
    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
    $token = Notification::sent($user, ResetPassword::class)->sole()->token;
    $input = ['token' => $token, 'email' => $user->email, 'password' => 'reset-password', 'password_confirmation' => 'reset-password'];
    $this->get(route('password.reset', $token))->assertOk();
    $this->post(route('password.update'), [...$input, 'token' => 'invalid'])->assertSessionHasErrors('email');
    $this->post(route('password.update'), [...$input, 'password_confirmation' => 'different'])->assertSessionHasErrors('password');
    $resetBrowser = session()->getId();
    session()->flush();
    $this->withCookie(config('session.cookie'), $browser)->get($url)->assertOk();
    $this->assertAuthenticatedAs($user, 'web');

    session()->flush();
    Auth::forgetGuards();
    $this->withCookie(config('session.cookie'), $resetBrowser);
    $this->post(route('password.update'), $input)->assertSessionHasNoErrors()->assertRedirect(route('login'));
    $this->post(route('password.update'), $input)->assertSessionHasErrors('email');
    $this->assertGuest('web');
    expect(Password::tokenExists($user, $token))->toBeFalse();

    $this->withCredentials()->withCookie(config('session.cookie'), $browser)->getJson($url)->assertUnauthorized();
    $this->assertGuest('web');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'reset-password'])->assertRedirect();
    $this->assertAuthenticatedAs($user, 'web');
})->with(['dashboard', 'settings/profile']);

it('rejects a pending Fortify challenge after a password reset without consuming the recovery code', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('two-factor.login');
    $attempt = session('login.attempt');
    $browser = session()->getId();
    session()->flush();

    $this->post(route('password.update'), [
        'token' => Password::createToken($user), 'email' => $user->email,
        'password' => 'reset-password', 'password_confirmation' => 'reset-password',
    ])->assertSessionHasNoErrors()->assertRedirectToRoute('login');
    $this->withCookie(config('session.cookie'), $browser)->post(route('two-factor.login.store'), [
        'attempt' => $attempt, 'recovery_code' => 'recovery-code-1',
    ])->assertRedirectToRoute('login');
    $this->assertGuest('web');
    expect($user->fresh()->recoveryCodes())->toBe(['recovery-code-1']);
});

it('rolls back the password and session revocation when completing a reset fails', function () {
    $user = User::factory()->create();
    $before = $user->fresh();
    $token = Password::createToken($user);
    Event::listen(PasswordResetEvent::class, fn () => throw new RuntimeException('Reset completion failed.'));

    $this->post(route('password.update'), [
        'token' => $token, 'email' => $user->email,
        'password' => 'reset-password', 'password_confirmation' => 'reset-password',
    ])->assertServerError();

    expect($user->fresh()->password)->toBe($before->password)
        ->and($user->fresh()->employee_session_version)->toBe($before->employee_session_version)
        ->and($user->fresh()->remember_token)->toBe($before->remember_token)
        ->and(Password::tokenExists($user, $token))->toBeTrue();
});
