<?php

namespace App\Data;

use App\Enums\ApprovalAction;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class ApprovalInput
{
    public function __construct(
        public string $approval,
        public ApprovalAction $action,
        public ?string $selection = null,
        #[SensitiveParameter] public ?string $pin = null,
    ) {
        if ($action === ApprovalAction::Confirm && (! $selection || ! preg_match('/\A[0-9]{6}\z/', (string) $pin))) {
            throw new InvalidArgumentException('Confirmation requires a selected employee and a six-digit PIN.');
        }
    }
}
