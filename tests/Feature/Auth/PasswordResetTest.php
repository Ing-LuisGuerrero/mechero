<?php

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use App\Services\DashboardSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\PasswordReset as PasswordResetEvent;
use Illuminate\Auth\Notifications\ResetPassword;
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

it('ends every Dashboard session and pending login only after a password reset completes', function () {
    $user = User::factory()->make();
    $user->save();
    $restaurant = app(CreateTeam::class)->handle($user, 'Restaurant');
    $sessions = app(DashboardSessions::class);
    $laptop = $sessions->authenticateWithPassword($user->email, 'password');
    $phone = $sessions->authenticateWithPassword($user->email, 'password');
    $pending = $sessions->beginPasswordLogin($user->email, 'password');
    $access = fn (string $credential) => $sessions->withAccess($restaurant, $credential, false, fn (User $actor) => $actor->id);

    $coworker = User::factory()->make();
    $coworker->save();
    $coworkerCredential = $sessions->authenticateWithPassword($coworker->email, 'password');

    Notification::fake();
    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
    $token = Notification::sent($user, ResetPassword::class)->sole()->token;
    $input = ['token' => $token, 'email' => $user->email, 'password' => 'reset-password', 'password_confirmation' => 'reset-password'];
    $this->get(route('password.reset', $token))->assertOk();
    $this->post(route('password.update'), [...$input, 'token' => 'invalid'])->assertSessionHasErrors('email');
    $this->post(route('password.update'), [...$input, 'password_confirmation' => 'different'])->assertSessionHasErrors('password');
    expect($access($laptop))->toBe($user->id)->and($access($phone))->toBe($user->id);

    $this->post(route('password.update'), $input)->assertSessionHasNoErrors()->assertRedirect(route('login'));
    foreach ([$laptop, $phone] as $credential) {
        expect(fn () => $access($credential))->toThrow(AuthorizationException::class);
        expect(fn () => $sessions->recordActivity($credential))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $sessions->completeLogin($pending['attempt_id'], $pending['credential']))->toThrow(AuthorizationException::class);
    $sessions->recordActivity($coworkerCredential);
    $fresh = $sessions->authenticateWithPassword($user->email, 'reset-password');
    expect($access($fresh))->toBe($user->id);
    $this->post(route('password.update'), $input)->assertSessionHasErrors('email');
    expect($access($fresh))->toBe($user->id);
    $this->assertGuest('web');
    expect(Password::tokenExists($user, $token))->toBeFalse();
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
