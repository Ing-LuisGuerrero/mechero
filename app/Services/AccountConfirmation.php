<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

final readonly class AccountConfirmation
{
    public function __construct(private AccountSecondFactor $secondFactor) {}

    /** Check after validating the review, under the account write lock. A recovery code is single use. */
    public function verify(
        User $actor, string $action, #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode,
    ): void {
        $key = $action.':'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new AuthenticationException('Too many attempts. Try again in a minute.');
        }
        try {
            if (! Hash::check($password, $actor->password)) {
                throw new AuthorizationException;
            }
            $this->secondFactor->verify($actor, $code, $recoveryCode);
        } catch (AuthorizationException) {
            RateLimiter::hit($key);

            throw new AuthenticationException('Could not verify your account. Check your credentials and try again.');
        }
    }
}
