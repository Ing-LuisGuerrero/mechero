<?php

namespace App\Http\Middleware;

use App\Http\Responses\AreaRequestError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs after cookie decryption, before session startup and any authentication or route binding. */
final class SelectBrowserMode
{
    public const string COOKIE = '__Host-mechero_terminal_mode';

    public static function cookieName(Request $request): string
    {
        return app()->isLocal() && ! $request->isSecure() ? 'mechero_terminal_mode_local' : self::COOKIE;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $mode = $request->cookie(self::cookieName($request));
        $active = is_string($mode) && preg_match('/\A[a-f0-9]{64}\z/', $mode);
        if ($request->routeIs('terminal.*')) {
            if (! $request->isSecure() && ! app()->isLocal()) {
                return AreaRequestError::HttpsRequired->toResponse($request);
            }
            if ($active) {
                $request->attributes->set('terminalBrowser', hash('sha256', $mode));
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
