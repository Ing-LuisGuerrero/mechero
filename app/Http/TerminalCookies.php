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
    public function __construct(private DatabaseClock $clock) {}

    private function prefix(Request $request): string
    {
        return $request->isSecure() ? '__Host-mechero_device_' : 'mechero_device_local_';
    }

    public function proof(Request $request, string $generation): string
    {
        $proof = $request->cookie($this->prefix($request).$generation);

        return is_string($proof) ? $proof : '';
    }

    public function stage(Request $request, JsonResponse $response, string $generation, #[SensitiveParameter] string $proof): void
    {
        $response->withCookie(Cookie::create($this->prefix($request).$generation, $proof, expire: now()->addDays(31),
            secure: $request->isSecure(), httpOnly: true, sameSite: 'lax'));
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
        $prefix = $this->prefix($request);
        foreach ($request->cookies->keys() as $name) {
            if (str_starts_with($name, $prefix) && ! in_array($name, [$prefix.$current, $prefix.$pending], true)) {
                $response->withCookie(Cookie::create($name, '', expire: 1, secure: $request->isSecure(), httpOnly: true, sameSite: 'lax'));
            }
        }
    }
}
