<?php

namespace App\Http\Controllers;

use App\Exceptions\ServiceSignInRequired;
use App\Http\ApprovalRequest;
use App\Http\OrderRequest;
use App\Http\PersonalServiceCookies;
use App\Http\SeatingInput;
use App\Http\TicketSelection;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use App\Services\BillOrders;
use App\Services\PersonalServiceSessions;
use App\Services\ServiceWorkspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalServiceController extends Controller
{
    public function bills(Request $request, PersonalServiceCookies $cookies, PersonalServiceSessions $sessions, ServiceWorkspace $workspace, BillOrders $orders, string $restaurant, string $branch, ?int $visit = null): JsonResponse
    {
        $credential = $cookies->credential($request);
        abort_unless($credential && $request->user('personal_service'), 403);
        abort_unless(hash_equals($cookies->sessionBinding($credential), (string) $request->header('X-Service-Session')), 409);
        abort_unless($this->validBranchId($branch), 404);
        $seating = match (true) {
            $request->routeIs('service.bills') => SeatingInput::from($request),
            $request->routeIs('service.approvals') => ApprovalRequest::from($request),
            default => null,
        };
        $order = $request->routeIs('service.orders') ? OrderRequest::from($request) : null;
        $team = Team::query()->where('slug', $restaurant)->firstOrFail();
        $location = $team->branches()->findOrFail($branch);
        $device = $cookies->device($request, $credential);

        try {
            return response()->json($sessions->withAccess($team, $location, $credential,
                function (User $actor, Team $current, Branch $destination) use ($request, $workspace, $order, $orders, $seating, $visit, $device) {
                    if ($order !== null) {
                        $result = $orders->handle($current, $actor, $destination, $order);
                        if ($result['cancelled'] ?? false) {
                            $result['floor'] = $workspace->sections($current, $actor, $destination, $device);
                        }

                        return $result;
                    }

                    return match (true) {
                        $visit !== null => $workspace->history($current, $actor, $destination, $visit),
                        $request->routeIs('service.tickets') => $workspace->tickets($current, $actor, $destination, TicketSelection::from($request)),
                        $seating !== null => $workspace->saveSeating($current, $actor, $destination, $seating, $device),
                        default => $workspace->sections($current, $actor, $destination, $device),
                    };
                }));
        } catch (ServiceSignInRequired) {
            abort(403);
        }
    }

    public function show(Request $request, PersonalServiceCookies $cookies, PersonalServiceSessions $sessions, ServiceWorkspace $workspace, ?string $restaurant = null, ?string $branch = null): Response|RedirectResponse
    {
        $credential = $cookies->credential($request);
        if (! $credential || ! $request->user('personal_service')) {
            return to_route('service-sign-in', compact('restaurant', 'branch'), 303);
        }

        try {
            $choices = $sessions->destinations($credential, $branch === null ? $restaurant : null);
            $props = ['session' => $cookies->sessionBinding($credential), 'revision' => $sessions->destinationRevision($choices)];
            if ($branch === null) {
                $selected = $restaurant === null ? null : collect($choices)->firstWhere('slug', '===', $restaurant);

                return Inertia::render('auth/service-branches', [...$props,
                    'restaurants' => $selected ? [$selected] : $choices,
                    'canSwitch' => $selected !== null && count($choices) > 1,
                    'unavailable' => ($restaurant !== null && ! $selected) || $request->boolean('unavailable'),
                ]);
            }

            if (! $this->validBranchId($branch)) {
                return to_route('service.index', ['unavailable' => 1], 303);
            }
            $team = Team::query()->where('slug', $restaurant)->first();
            $location = $team?->branches()->find($branch);
            if (! $team || ! $location) {
                return to_route('service.index', ['unavailable' => 1], 303);
            }

            return $sessions->withAccess($team, $location, $credential, fn (User $actor, Team $current, Branch $destination) => Inertia::render('auth/service-branch', [
                ...$props,
                'restaurant' => $current->name,
                'branch' => $destination->label(),
                'employee' => $actor->name,
                ...$workspace->sections($current, $actor, $destination, $cookies->device($request, $credential)),
            ]));
        } catch (ServiceSignInRequired) {
            return to_route('service-sign-in', compact('restaurant', 'branch'), 303);
        } catch (AuthorizationException) {
            return $branch === null ? to_route('service-sign-in', compact('restaurant'), 303)
                : to_route('service.index', ['unavailable' => 1], 303);
        }
    }

    private function validBranchId(string $branch): bool
    {
        return filter_var($branch, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }
}
