<?php

namespace App\Http\Middleware;

use App\Http\PersonalServiceCookies;
use App\Http\Responses\AreaRequestError;
use Closure;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ProtectAreaLogin extends PreventRequestForgery
{
    public function __construct(Application $app, Encrypter $encrypter, private PersonalServiceCookies $service)
    {
        parent::__construct($app, $encrypter);
    }

    /** @param Request $request */
    public function handle($request, Closure $next): Response
    {
        // Only the Laravel session may restore a web login, never a persistent remember cookie.
        $request->cookies->remove(Auth::guard('web')->getRecallerName());
        if ($request->routeIs('login.store', 'passkey.login')) {
            $request->merge(['remember' => false]);
        }
        $service = $request->routeIs('service-login.*', 'service-sign-in', 'service.*');
        if (! $request->isSecure() && ! app()->environment(['local', 'testing'])
            && ($request->is('settings', 'settings/*') || $request->routeIs('login', 'login.store', 'passkey.login', 'passkey.login-options', 'two-factor.login', 'two-factor.login.store'))) {
            return AreaRequestError::HttpsRequired->toResponse($request);
        }
        $dashboardLogin = $request->routeIs('login') && $request->boolean('dashboard');
        if (! $service && ! $dashboardLogin && ! $request->routeIs('terminal.*', 'dashboard-sign-in', 'restaurants', 'dashboard', 'establishment.*', 'employees', 'owner-note', 'roles', 'role-creation.*', 'terminal-management', 'terminals.*', 'deactivation.*', 'termination.*', 'reactivation.*', 'delegation.*', 'assignments.*', 'employee-invitations.*', 'products.*')) {
            return $next($request);
        }

        if ($request->routeIs('service-login.*', 'service.approvals', 'role-creation.*', 'terminals.*', 'owner-note') || ($request->routeIs('terminal.*') && ! $request->routeIs('terminal.show', 'terminal.service'))) {
            $request->headers->set('Accept', 'application/json');
        }
        if ($request->routeIs('service-login.session', 'service-login.activity', 'service-login.sign-out', 'service.floor', 'service.tickets', 'service.history')) {
            // Activity can race a form redirect or account logout. Read Laravel's
            // CSRF state without saving a stale account session or aging flash.
            $session = app(StartSession::class)->getSession($request);
            $session->setRequestOnHandler($request);
            $session->start();
            $request->setLaravelSession($session);
        }
        $allowed = $service ? $this->service->allowsTransport($request) : $request->isSecure() || app()->isLocal()
            || (app()->environment('testing') && config('auth.allow_insecure_dashboard') === true);
        if (! $allowed) {
            return AreaRequestError::HttpsRequired->toResponse($request);
        }
        if (! $this->isReading($request) && ($request->header('Origin') !== $request->getSchemeAndHttpHost()
            || ! in_array($request->header('Sec-Fetch-Site'), [null, 'same-origin'], true))) {
            return AreaRequestError::OriginMismatch->toResponse($request);
        }
        if (! $this->isReading($request) && ! $this->tokensMatch($request)) {
            // Reuse Laravel's token verification, requiring it in addition to
            // origin checks, even where the default middleware accepts either.
            return AreaRequestError::TokenMismatch->toResponse($request);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
