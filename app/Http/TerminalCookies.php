<?php

namespace App\Http;

use App\Models\ServiceTerminal;
use App\Services\DatabaseClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;

final class TerminalCookies
{
    private const string PREFIX = '__Host-mechero_device_';

    public function __construct(private DatabaseClock $clock) {}

    public function proof(Request $request, string $generation): string
    {
        $proof = $request->cookie(self::PREFIX.$generation);

        return is_string($proof) ? $proof : '';
    }

    public function stage(JsonResponse $response, string $generation, #[SensitiveParameter] string $proof): void
    {
        $response->withCookie(Cookie::create(self::PREFIX.$generation, $proof, expire: now()->addDays(31), secure: true, httpOnly: true, sameSite: 'lax'));
    }

    public function current(Request $request): ?ServiceTerminal
    {
        $device = ServiceTerminal::where('browser_hash', $request->attributes->get('terminalBrowser'))->first();
        if (! $device || ! $device->credential_hash || $device->status($this->clock->now()) !== 'authorized') {
            return null;
        }
        $proof = $this->proof($request, (string) $device->generation);

        return hash_equals($device->credential_hash, hash('sha256', $proof)) ? $device : null;
    }

    public function discardUnused(Request $request, JsonResponse $response, ?string $current, ?string $pending): void
    {
        foreach ($request->cookies->keys() as $name) {
            if (str_starts_with($name, self::PREFIX) && ! in_array($name, [self::PREFIX.$current, self::PREFIX.$pending], true)) {
                $response->withCookie(Cookie::create($name, '', expire: 1, secure: true, httpOnly: true, sameSite: 'lax'));
            }
        }
    }
}
