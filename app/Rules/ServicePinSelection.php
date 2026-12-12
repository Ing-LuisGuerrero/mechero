<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use SensitiveParameter;

/** For choosing a new PIN only. Never apply selection rules at terminal unlock. */
final class ServicePinSelection implements ValidationRule
{
    /** @return list<string|self> */
    public static function rules(): array
    {
        return ['bail', 'required', new self, 'confirmed'];
    }

    public function validate(string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{6}\z/', $value)) {
            $fail(__('Enter exactly six digits for your Service PIN.'));

            return;
        }

        if ($value === str_repeat($value[0], 6) || str_contains('0123456789', $value) || str_contains('9876543210', $value)) {
            $fail(__('Avoid six identical digits or a straight ascending or descending sequence.'));
        }
    }
}
