<?php

namespace App\Http\Middleware;

use App\Http\DashboardCookies;
use Closure;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

class ProtectDashboardLogin extends PreventRequestForgery
{
    public function __construct(Application $app, Encrypter $encrypter, private DashboardCookies $cookies)
    {
        parent::__construct($app, $encrypter);
    }

    /** @param Request $request */
    public function handle($request, Closure $next): Response
    {
        if (! $request->routeIs('dashboard-login.*', 'dashboard-sign-in', 'restaurants', 'dashboard', 'employees', 'owner-note', 'roles', 'role-creation.*', 'terminal-management', 'terminals.*', 'deactivation.*', 'termination.*', 'reactivation.*', 'delegation.*', 'assignments.*', 'employee-invitations.*', 'products.*')) {
            return $next($request);
        }

        if ($request->routeIs('dashboard-login.*', 'role-creation.*', 'terminals.*', 'owner-note')) {
            $request->headers->set('Accept', 'application/json');
        }
        if ($request->routeIs('dashboard-login.session', 'dashboard-login.activity', 'dashboard-login.sign-out')) {
            // Activity can race a form redirect or account logout. Read Laravel's
            // CSRF state without saving a stale account session or aging flash.
            $session = app(StartSession::class)->getSession($request);
            $session->setRequestOnHandler($request);
            $session->start();
            $request->setLaravelSession($session);
        }
        if (! $this->cookies->allowsTransport($request)) {
            $response = response()->json(['message' => 'Dashboard authentication requires HTTPS.'], 400);
        } elseif (! $this->isReading($request) && ($request->header('Origin') !== $request->getSchemeAndHttpHost()
            || ! in_array($request->header('Sec-Fetch-Site'), [null, 'same-origin'], true))) {
            $response = response()->json(['message' => 'A same-origin request is required.'], 403);
        } elseif (! $this->isReading($request) && ! $this->tokensMatch($request)) {
            // Reuse Laravel's token verification, requiring it in addition to
            // origin checks, even where the default middleware accepts either.
            $response = response()->json(['message' => 'CSRF token mismatch.'], 419);
        } else {
            $response = $next($request);
        }

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
