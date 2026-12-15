<?php

namespace App\Http\Middleware;

use App\Tenancy\RestaurantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    public function __construct(private RestaurantContext $context) {}

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Inertia needs Web Crypto to write encrypted history entries.
        Inertia::encryptHistory($request->isSecure());
        $areaProps = [
            'name' => config('app.name'),
            'localHttp' => app()->isLocal() && ! $request->isSecure(),
        ];
        if ($request->routeIs('terminal.*')) {
            Inertia::pullFlashed($request);

            return $areaProps;
        }

        // Laravel's redirect flash is shared by both browser lanes. Only the
        // originating session and restaurant may consume catalog feedback.
        $source = $request->session()->get('dashboard_redirect');
        $destination = $request->attributes->get('dashboard')['binding'] ?? null;
        $areaPage = $request->routeIs('dashboard-sign-in', 'service-sign-in', 'service.*');
        if ($source !== $destination || $areaPage || $request->routeIs('restaurants')) {
            Inertia::pullFlashed($request);
            $request->session()->forget('errors');
        }
        if ($request->routeIs('login') && $request->boolean('dashboard')) {
            return [...parent::share($request), 'name' => config('app.name')];
        }
        if ($request->routeIs('restaurants')) {
            return ['name' => config('app.name'), 'restaurants' => $request->attributes->get('restaurants')];
        }
        if ($areaPage) {
            return $areaProps;
        }
        if ($request->routeIs('dashboard', 'establishment.*', 'employees', 'roles', 'terminal-management', 'deactivation.*', 'termination.*', 'reactivation.*', 'delegation.*', 'assignments.*', 'employee-invitations.*', 'products.*')) {
            return [
                ...parent::share($request),
                'name' => config('app.name'),
                'dashboard' => $request->attributes->get('dashboard'),
                'currentTeam' => $this->context->restaurant()->only(['id', 'name', 'slug']),
                'sidebarOpen' => $request->cookie('sidebar_state') !== 'false',
            ];
        }

        $user = $request->user();
        $navigationTeam = fn () => $this->context->isEstablished() ? $this->context->restaurant() : $user?->preferredTeam();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user?->only(['id', 'name', 'email', 'email_verified_at', 'created_at', 'updated_at']),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'currentTeam' => fn () => ($team = $navigationTeam()) ? $user?->toUserTeam($team, $team) : null,
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true, currentTeam: $navigationTeam()) ?? [],
        ];
    }
}
