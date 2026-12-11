<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use SensitiveParameter;

class AccountSecondFactor
{
    public function __construct(private TwoFactorAuthenticationProvider $twoFactor) {}

    /** The caller must hold the current account's exclusive lock in its transaction. */
    public function verify(User $user, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recoveryCode): void
    {
        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return;
        }
        $recovery = $recoveryCode === null ? null : collect($user->recoveryCodes())
            ->first(fn (string $stored) => hash_equals($stored, $recoveryCode));
        if ($recovery !== null) {
            $user->replaceRecoveryCode($recovery);
        } elseif ($code === null || ! $this->twoFactor->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code)) {
            throw new AuthorizationException('Fresh account authentication is required.');
        }
    }
}
