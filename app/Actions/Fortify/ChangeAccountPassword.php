<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\AccountSecondFactor;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

class ChangeAccountPassword
{
    public function __construct(private AccountSecondFactor $secondFactor) {}

    public function handle(
        User $user,
        #[SensitiveParameter] string $currentPassword,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?string $code = null,
        #[SensitiveParameter] ?string $recoveryCode = null,
    ): User {
        return DB::transaction(function () use ($user, $currentPassword, $password, $code, $recoveryCode): User {
            // The same account lock orders fresh login, protected Dashboard work
            // and password changes. Never verify against the guard's cached user.
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! Hash::check($currentPassword, $current->password)) {
                throw new AuthenticationException('The current password is incorrect.');
            }
            $this->secondFactor->verify($current, $code, $recoveryCode);
            $current->forceFill([
                'password' => $password,
                'employee_session_version' => $current->employee_session_version + 1,
            ])->save();

            return $current;
        });
    }
}
