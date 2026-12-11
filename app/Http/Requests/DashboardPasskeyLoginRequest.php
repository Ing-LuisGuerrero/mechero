<?php

namespace App\Http\Requests;

use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;

class DashboardPasskeyLoginRequest extends PasskeyVerificationRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'challenge_id' => ['required', 'integer', 'min:1']];
    }
}
