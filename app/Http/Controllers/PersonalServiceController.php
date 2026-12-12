<?php

namespace App\Http\Controllers;

use App\Http\PersonalServiceCookies;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use App\Services\PersonalServiceSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalServiceController extends Controller
{
    public function __invoke(Request $request, PersonalServiceCookies $cookies, PersonalServiceSessions $sessions, ?string $restaurant = null, ?int $branch = null): Response|RedirectResponse
    {
        $credential = $cookies->credential($request);
        if (! $credential || ! $request->user('personal_service')) {
            return to_route('service-sign-in', status: 303);
        }

        try {
            $choices = $sessions->destinations($credential);
            $props = ['session' => $cookies->sessionBinding($credential), 'revision' => $sessions->destinationRevision($choices)];
            if ($restaurant === null) {
                return Inertia::render('auth/service-branches', [...$props, 'restaurants' => $choices]);
            }

            $team = Team::query()->where('slug', $restaurant)->first();
            $location = $team?->branches()->find($branch);
            if (! $team || ! $location) {
                return to_route('service.index', status: 303);
            }

            return $sessions->withAccess($team, $location, $credential, fn (User $actor, Team $current, Branch $destination) => Inertia::render('auth/service-branch', [...$props, 'restaurant' => $current->name, 'branch' => $destination->name]));
        } catch (AuthorizationException) {
            return to_route($restaurant === null ? 'service-sign-in' : 'service.index', status: 303);
        }
    }
}
