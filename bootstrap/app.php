<?php

use App\Exceptions\AreaLoginUnavailable;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitTerminalTraffic;
use App\Http\Middleware\ProtectAreaLogin;
use App\Http\Middleware\SelectBrowserMode;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo(fn () => route('teams.index'));
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);
        // OrderRequest needs the original note before normalization can strip NUL.
        $middleware->trimStrings(except: ['service_pin', 'service_pin_confirmation', 'note']);

        // Run after session/CSRF-token initialization, before default CSRF and
        // any authentication, context resolution or Inertia shared payload.
        $middleware->prependToPriorityList(StartSession::class, SelectBrowserMode::class);
        $middleware->appendToPriorityList(ShareErrorsFromSession::class, ProtectAreaLogin::class);
        $middleware->appendToPriorityList(ProtectAreaLogin::class, AuthenticateSession::class);
        $middleware->appendToPriorityList(AuthenticateSession::class, LimitTerminalTraffic::class);
        $middleware->appendToPriorityList(LimitTerminalTraffic::class, EnsureDashboardAccess::class);
        $middleware->web(prepend: [SelectBrowserMode::class, ProtectAreaLogin::class], append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetTeamUrlDefaults::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'recovery_code', 'service_pin', 'service_pin_confirmation']);

        // Database errors can include bound pairing or PIN data. Never log the query or request.
        $exceptions->report(function (Throwable $exception) {
            if (app()->bound('request') && request()->routeIs('terminal.*', 'terminals.*', 'service.approvals')) {
                Log::error('Terminal request failed.', ['operation' => request()->route()->getName(), 'failure' => $exception::class]);

                return false;
            }
        });
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->routeIs('terminal.*', 'terminals.*', 'service.approvals') || $exception instanceof ValidationException || $exception instanceof HttpResponseException) {
                return null;
            }
            if ($exception instanceof HttpExceptionInterface) {
                return response()->json(['message' => 'Terminal request denied.'], $exception->getStatusCode(), ['Cache-Control' => 'no-store, private'] + $exception->getHeaders());
            }

            return response()->json(['message' => 'Terminal service is unavailable.'], 503, ['Cache-Control' => 'no-store, private']);
        });

        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            // Laravel wraps AuthorizationException before render callbacks.
            if ($request->routeIs('service-login.*') && $exception->getPrevious() instanceof AreaLoginUnavailable) {
                return response()->json(['message' => __('This sign-in expired or is no longer current. Start again.')], 409);
            }
        });

        $exceptions->render(function (ValidationException $exception, Request $request): void {
            if ($request->routeIs('login.store')) {
                $query = $request->boolean('dashboard') ? $request->only('dashboard', 'restaurant', 'section') : [];
                $exception->redirectTo(route('login', $query));
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
