<?php

namespace App\Data;

use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class EmploymentConfirmation
{
    public function __construct(
        public string $attempt,
        public string $revision,
        #[SensitiveParameter] public ?string $reason = null,
        #[SensitiveParameter] public ?string $password = null,
        #[SensitiveParameter] public ?string $code = null,
        #[SensitiveParameter] public ?string $recoveryCode = null,
    ) {
        if (! Str::isUuid($attempt)) {
            throw new InvalidArgumentException('An employment change attempt must be a UUID.');
        }
    }
}
