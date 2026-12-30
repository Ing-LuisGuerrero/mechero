<?php

namespace App\Data;

use App\Models\ServiceTerminal;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/** Only the current login can answer a request. Recency belongs to the device across logins. */
final readonly class ServiceDevice
{
    private function __construct(public string $session, public string $profile, public ?CarbonImmutable $deadline) {}

    public static function personal(#[SensitiveParameter] string $credential, #[SensitiveParameter] string $profile): self
    {
        return new self(hash('sha256', $credential), hash('sha256', 'personal:'.$profile), null);
    }

    public static function terminal(ServiceTerminal $terminal, CarbonImmutable $deadline): self
    {
        return new self(hash('sha256', (string) $terminal->screen_version), hash('sha256', 'terminal:'.$terminal->id), $deadline);
    }
}
