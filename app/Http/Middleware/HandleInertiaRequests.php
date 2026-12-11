<?php

namespace App\Http\Middleware;

use App\Tenancy\RestaurantContext;
use Illuminate\Http\Request;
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
        if ($request->routeIs('dashboard-sign-in')) {
            return ['name' => config('app.name')];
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
