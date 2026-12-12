<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs after cookie decryption, before session startup and any authentication or route binding. */
final class SelectBrowserMode
{
    public const string COOKIE = '__Host-mechero_terminal_mode';

    public function handle(Request $request, Closure $next): Response
    {
        $active = $request->hasCookie(self::COOKIE);
        if ($request->routeIs('terminal.*')) {
            if (! $request->isSecure()) {
                return response('Terminal mode requires HTTPS.', 400, ['Cache-Control' => 'no-store, private']);
            }
            if ($request->routeIs('terminal.show') || ($active ? ! $request->routeIs('terminal.enter') : $request->routeIs('terminal.enter'))) {
                return $next($request);
            }
        } elseif (! $active) {
            return $next($request);
        } elseif ($request->isMethod('GET') && ! $request->expectsJson() && ! $request->inertia()) {
            return response('', 303, ['Location' => route('terminal.show'), 'Cache-Control' => 'no-store, private']);
        }

        return response('', 409, ['Cache-Control' => 'no-store, private', 'X-Inertia-Location' => route('terminal.show')]);
    }
}
