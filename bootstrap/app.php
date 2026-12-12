<?php

use App\Exceptions\DashboardLoginUnavailable;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ProtectDashboardLogin;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo(fn () => route('teams.index'));
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);
        $middleware->trimStrings(except: ['service_pin', 'service_pin_confirmation']);

        // Run after session/CSRF-token initialization, before default CSRF and
        // any authentication, context resolution or Inertia shared payload.
        $middleware->appendToPriorityList(ShareErrorsFromSession::class, ProtectDashboardLogin::class);
        $middleware->appendToPriorityList(ProtectDashboardLogin::class, EnsureDashboardAccess::class);
        $middleware->web(prepend: [ProtectDashboardLogin::class], append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetTeamUrlDefaults::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'recovery_code', 'service_pin', 'service_pin_confirmation']);

        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            // Laravel wraps AuthorizationException before render callbacks.
            if ($request->routeIs('dashboard-login.*') && $exception->getPrevious() instanceof DashboardLoginUnavailable) {
                return response()->json(['message' => __('This sign-in expired or is no longer current. Start again.')], 409);
            }
        });

        $exceptions->render(function (ValidationException $exception, Request $request): void {
            if ($request->routeIs('login.store')) {
                $exception->redirectTo(route('login', $request->only('invitation')));
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
