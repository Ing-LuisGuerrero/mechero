<?php

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileDeleteRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'attempt' => ['required', 'uuid'],
            'revision' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/', 'prohibits:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:255', 'prohibits:code'],
        ];
    }
}
