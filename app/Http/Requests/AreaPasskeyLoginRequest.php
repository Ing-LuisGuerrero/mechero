<?php

namespace App\Http\Requests;

use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;

class AreaPasskeyLoginRequest extends PasskeyVerificationRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'challenge_id' => ['required', 'integer', 'min:1']];
    }
}
