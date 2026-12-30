<?php

namespace App\Http\Middleware;

use App\Enums\AccessPermission;
use App\Enums\DashboardDestination;
use App\Enums\ManagementAction;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAccess;
use App\Services\DashboardManagement;
use App\Services\EffectivePermissions;
use App\Services\TerminalAdministration;
use App\Tenancy\RestaurantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureDashboardAccess
{
    public function __construct(
        private DashboardAccess $access,
        private RestaurantContext $context,
        private EffectivePermissions $permissions,
        private TerminalAdministration $terminals,
        private Gate $gate,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $destination = DashboardDestination::tryFrom((string) $request->route()?->getName());
        if ($request->user() && ! $request->user()->hasVerifiedEmail()) {
            abort_unless($request->isMethod('GET') && ! $request->expectsJson(), 403);

            return to_route('verification.notice');
        }
        if (! $request->user()) {
            if ($request->routeIs('role-creation.*', 'terminals.*', 'owner-note')) {
                return response()->json(['message' => 'Sign in to Dashboard again.'], 401);
            }

            $target = $destination ? ['restaurant' => $request->route('current_team')] : [];
            if ($destination && $destination !== DashboardDestination::Home) {
                $target['section'] = $destination->value;
            }

            $login = route('login', ['dashboard' => 1, ...$target]);

            return $request->inertia() ? Inertia::location($login) : redirect($login, 303);
        }

        try {
            if ($request->routeIs('restaurants')) {
                $request->attributes->set('restaurants', $this->access->restaurantChoices($request->user()));

                return $next($request);
            }

            // Check entry before Laravel binds a product or shares page data.
            $restaurant = Team::query()->where('is_personal', false)->where('slug', $request->route('current_team'))->first();
            if (! $restaurant && $destination) {
                throw new AuthorizationException;
            }
            abort_if($restaurant === null, 404);
            $write = match ($request->route()?->getName()) {
                'dashboard', 'employees', 'roles', 'deactivation.review', 'termination.review', 'delegation.edit', 'assignments.edit', 'employee-invitations.index', 'products.index', 'products.create', 'products.edit' => false,
                'reactivation.edit', 'terminal-management', 'terminals.index', 'terminals.review', 'owner-note', 'establishment.index' => false,
                'establishment.withdraw', 'establishment.reactivate',
                'establishment.store', 'establishment.headquarters', 'establishment.rename', 'establishment.renameBranch',
                'establishment.region', 'establishment.business', 'establishment.location', 'establishment.hours',
                'establishment.modes', 'establishment.tableDraft', 'establishment.applyTable', 'establishment.activate', 'establishment.suspend',
                'establishment.close', 'establishment.reopen', 'establishment.confirmTableName', 'establishment.unqueueTableName',
                'establishment.tableCapacityDraft', 'establishment.confirmTableCapacity', 'establishment.unqueueTableCapacity',
                'establishment.tableAvailability', 'establishment.queueTable', 'establishment.unqueueTable', 'establishment.resourceCutoff',
                'establishment.zoneDraft', 'establishment.discardZoneDraft', 'establishment.confirmZone', 'establishment.unqueueZone',
                'establishment.tableZoneDraft', 'establishment.confirmTableZone', 'establishment.unqueueTableZone',
                'establishment.workAreaDraft', 'establishment.applyWorkArea', 'establishment.queueWorkArea', 'establishment.unqueueWorkArea',
                'establishment.areaAssignmentDraft', 'establishment.applyAreaAssignment', 'establishment.queueAreaAssignment', 'establishment.unqueueAreaAssignment',
                'terminals.revoke', 'terminals.pair', 'terminals.confirm',
                'deactivation.store', 'termination.store', 'reactivation.update',
                'employee-invitations.store', 'employee-invitations.replace', 'employee-invitations.resend', 'employee-invitations.cancel',
                'role-creation.review', 'role-creation.store', 'delegation.update', 'assignments.assign', 'assignments.remove',
                'products.store', 'products.update', 'products.categories.store', 'products.publish', 'products.unpublish' => true,
                default => abort(403),
            };

            return $this->access->withAccess($restaurant, $request->user(), $write, function (User $actor, Team $current, DashboardManagement $management) use ($request, $next, $write): Response {
                $binding = $this->access->restaurantBinding($current);
                $request->setUserResolver(fn () => $actor);
                if ($request->routeIs('products.*')) {
                    $this->authorizeCatalog($request, $management);
                }
                if ($request->routeIs('establishment.*')) {
                    $management->require(ManagementAction::ViewRestaurantConfiguration);
                    $request->attributes->set('dashboardManagement', $management);
                }
                if ($request->routeIs('role-creation.*')) {
                    $this->gate->forUser($actor)->authorize('createRole', $current);
                }
                if ($request->routeIs('delegation.*')) {
                    $this->gate->forUser($actor)->authorize('manageRoleDelegation', $current);
                }
                if ($request->routeIs('assignments.*')) {
                    $this->gate->forUser($actor)->authorize('viewRoleAssignments', $current);
                }
                if ($request->routeIs('employee-invitations.store')) {
                    $this->gate->forUser($actor)->authorize('inviteEmployees', $current);
                }
                if ($request->routeIs('employee-invitations.replace', 'employee-invitations.resend', 'employee-invitations.cancel')) {
                    $this->gate->forUser($actor)->authorize('administerInvitations', $current);
                }
                if ($request->routeIs('deactivation.*', 'termination.*', 'owner-note')) {
                    $this->gate->forUser($actor)->authorize('manageEmployment', $current);
                }
                if ($request->routeIs('reactivation.*')) {
                    $this->gate->forUser($actor)->authorize('manageEmployeeReactivations', $current);
                }
                $employees = $this->permissions->has($current, $actor, AccessPermission::ViewEmployees);
                $roles = $this->permissions->has($current, $actor, AccessPermission::ViewRoles);
                $terminals = $request->routeIs('terminals.*') ? [] : $this->terminals->branches($current, $actor);
                $invitations = $actor->can('viewInvitations', $current)
                    || ($current->withdrawn_at === null && $actor->can('inviteEmployees', $current));
                if ((! $terminals && $request->routeIs('terminal-management'))
                    || (! $invitations && $request->routeIs('employee-invitations.index'))
                    || (! $employees && $request->routeIs('employees'))
                    || (! $roles && $request->routeIs('roles'))) {
                    throw new AuthorizationException;
                }
                // An open form belongs to the original session and destination,
                // even if another tab signs in again as the same owner.
                if (($write || $request->routeIs('terminals.*', 'owner-note')) && ! hash_equals($binding, (string) $request->header('X-Dashboard-Context'))) {
                    throw new AuthorizationException;
                }
                if ($write && $current->withdrawn_at !== null && ! $request->routeIs('establishment.reactivate', 'assignments.remove', 'deactivation.store', 'termination.store', 'terminals.revoke')) {
                    throw new AuthorizationException;
                }
                $this->context->establish($current);
                $request->attributes->set('dashboard', [
                    'establishment' => $management->allows(ManagementAction::ViewRestaurantConfiguration),
                    'terminalBranches' => $request->routeIs('terminal-management') ? $terminals : [], 'terminals' => $terminals !== [],
                    'catalog' => $management->allows(ManagementAction::ViewSharedCatalog), 'employees' => $employees, 'roles' => $roles, 'invitations' => $invitations,
                    'readOnly' => $current->withdrawn_at !== null, 'binding' => $binding,
                ]);
                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException($response);
                }
                $destination = $request->route('current_team');
                if ($write && $response->isRedirect() && $destination instanceof Team) {
                    $request->session()->flash('dashboard_redirect', $this->access->restaurantBinding($destination));
                }

                return $response;
            }, writesAccount: $request->routeIs('termination.store', 'terminals.confirm', 'establishment.close', 'establishment.withdraw', 'establishment.reactivate'));
        } catch (AuthorizationException) {
            if ($request->routeIs('owner-note')) {
                return response()->json(['message' => 'Owner note unavailable.'], 403);
            }
            if ($request->routeIs('terminals.*')) {
                return response()->json(['message' => 'Terminal management is unavailable.'], 403);
            }
            if ($request->routeIs('role-creation.*')) {
                return response()->json(['message' => 'Role creation is unavailable. Reopen the restaurant.'], 403);
            }
            Inertia::flushShared();
            Inertia::pullFlashed($request);

            return Inertia::render('auth/dashboard-unavailable', ['name' => config('app.name'), 'errors' => (object) []])
                ->toResponse($request)->setStatusCode(403);
        }
    }

    private function authorizeCatalog(Request $request, DashboardManagement $management): void
    {
        $management->require(ManagementAction::ViewSharedCatalog);
        match ($request->route()?->getName()) {
            'products.index', 'products.create', 'products.edit', 'products.publish' => null,
            'products.categories.store' => $management->require(ManagementAction::CreateCategories),
            'products.store' => $management->require(ManagementAction::CreateProducts),
            'products.update' => $management->require(ManagementAction::EditSharedProductDefinitions),
            'products.unpublish' => $management->require(ManagementAction::WithdrawProductsFromMenu),
            default => throw new AuthorizationException,
        };
        if ($request->routeIs('products.store', 'products.update') && $request->has('price')) {
            $management->require(ManagementAction::EditRestaurantCatalogPrices);
        }
        if ($request->routeIs('products.publish') || ($request->routeIs('products.update') && $request->boolean('save_and_publish'))) {
            $management->requireCommercialReview(shared: true, branches: [], discard: false);
        }
    }
}
