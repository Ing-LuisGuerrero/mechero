<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        DB::transaction(function () use ($user, $input): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            $current->forceFill([
                'password' => $input['password'],
                'employee_session_version' => $current->employee_session_version + 1,
            ])->save();
            DB::table('service_pins')->whereIn('membership_id', DB::table('team_members')
                ->select('id')->where('user_id', $current->id))->update(['invalidated' => true]);
            $user->setRawAttributes($current->getAttributes(), sync: true);
        });
    }
}
