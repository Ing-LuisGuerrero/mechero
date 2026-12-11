<?php

namespace App\Http\Middleware;

use App\Http\DashboardCookies;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Tenancy\RestaurantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureDashboardAccess
{
    public function __construct(private DashboardCookies $cookies, private DashboardSessions $sessions, private RestaurantContext $context) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $credential = $this->cookies->credential($request);
        if ($credential === null || ! $request->user('dashboard')) {
            return $request->inertia() ? Inertia::location(route('dashboard-sign-in')) : to_route('dashboard-sign-in', status: 303);
        }
        $request->setUserResolver(fn () => auth('dashboard')->user());
        $request->attributes->set('dashboardSession', $this->cookies->sessionBinding($credential));

        try {
            if ($request->routeIs('restaurants')) {
                $request->attributes->set('restaurants', $this->sessions->availableRestaurants($credential));

                return $next($request);
            }

            // Check entry before Laravel binds a product or shares page data.
            $restaurant = Team::query()->where('is_personal', false)->where('slug', $request->route('current_team'))->firstOrFail();
            $write = match ($request->route()?->getName()) {
                'dashboard', 'products.index', 'products.create', 'products.edit' => false,
                'products.store', 'products.update', 'products.categories.store', 'products.publish', 'products.unpublish' => true,
                default => abort(403),
            };
            $binding = hash_hmac('sha256', (string) $restaurant->id, $credential);

            return $this->sessions->withAccess($restaurant, $credential, $write, function (User $actor, Team $current) use ($request, $next, $write, $binding): Response {
                $owner = $actor->id === $current->owner_id;
                if (! $owner && $request->routeIs('products.*')) {
                    throw new AuthorizationException;
                }
                // An open form belongs to the original session and destination,
                // even if another tab signs in again as the same owner.
                if ($write && ($current->withdrawn_at !== null || ! hash_equals($binding, (string) $request->header('X-Dashboard-Context')))) {
                    throw new AuthorizationException;
                }
                $this->context->establish($current);
                $request->attributes->set('dashboard', ['catalog' => $owner, 'readOnly' => $current->withdrawn_at !== null, 'binding' => $binding]);
                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException($response);
                }
                if ($write && $response->isRedirect()) {
                    $request->session()->flash('dashboard_redirect', $binding);
                }

                return $response;
            });
        } catch (AuthorizationException) {
            Inertia::flushShared();
            Inertia::pullFlashed($request);

            return Inertia::render('auth/dashboard-unavailable', ['name' => config('app.name'), 'errors' => (object) []])
                ->toResponse($request)->setStatusCode(403);
        }
    }
}
