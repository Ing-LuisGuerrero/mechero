<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Data\EmploymentConfirmation;
use App\Enums\EmploymentAction;
use App\Models\Team;
use App\Services\EmployeeLifecycle;
use DomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use SensitiveParameter;

class EmployeeLifecycleController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private EmployeeLifecycle $lifecycle) {}

    public function note(Request $request, Team $current_team, int $membership): JsonResponse
    {
        return response()->json(['note' => $this->lifecycle->ownerNote($current_team, $request->user(), $membership)]);
    }

    public function review(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $action = $request->routeIs('termination.review') ? EmploymentAction::Terminate : EmploymentAction::Deactivate;
        $review = $this->lifecycle->review($current_team, $request->user(), $action, $membership, $request->attributes->get('dashboard')['binding']);
        if ($review === null) {
            return to_route('employees', $current_team)->withErrors(['employment' => 'This employment is no longer eligible for that change.']);
        }

        return Inertia::render('employment-change', $review);
    }

    public function store(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $action = $request->routeIs('termination.store') ? EmploymentAction::Terminate : EmploymentAction::Deactivate;

        return $this->confirm($request, $current_team, $action, $membership, $request->attributes->get('dashboard')['binding']);
    }

    public function reviewDeparture(Request $request, Team $restaurant): Response|RedirectResponse
    {
        $review = $this->lifecycle->review($restaurant, $request->user(), EmploymentAction::Depart, null, $request->session()->getId());

        return $review === null ? to_route('teams.index') : Inertia::render('settings/departure', $review);
    }

    public function leave(Request $request, Team $restaurant): RedirectResponse
    {
        return $this->confirm($request, $restaurant, EmploymentAction::Depart, null, $request->session()->getId());
    }

    private function confirm(Request $request, Team $restaurant, EmploymentAction $action, ?int $membership, #[SensitiveParameter] string $binding): RedirectResponse
    {
        $departure = $action === EmploymentAction::Depart;
        $review = match ($action) {
            EmploymentAction::Deactivate => to_route('deactivation.review', [$restaurant, $membership]),
            EmploymentAction::Terminate => to_route('termination.review', [$restaurant, $membership]),
            EmploymentAction::Depart => to_route('teams.departure', $restaurant),
        };
        // Never flash credentials or the private reason to the shared account session.
        $validator = Validator::make($request->all(), [
            'attempt' => 'required|uuid', 'revision' => 'required|string|size:64',
            'confirmed' => 'accepted', 'reason' => $departure ? 'missing' : 'nullable|string|max:1000',
        ] + ($action->endsEmployment() ? $this->accountConfirmationRules() : []));
        if ($validator->fails()) {
            // Protected or foreign employments must not redirect to a review, even on malformed submissions.
            $this->lifecycle->authorize($restaurant, $request->user(), $action, $membership);

            return $review->withErrors($validator);
        }
        $data = $validator->validated();
        $input = new EmploymentConfirmation(
            $data['attempt'], $data['revision'], reason: $data['reason'] ?? null,
            password: $data['password'] ?? null, code: $data['code'] ?? null, recoveryCode: $data['recovery_code'] ?? null,
        );
        $redirect = $departure ? to_route('teams.index') : to_route('employees', $restaurant);
        try {
            $changed = $this->lifecycle->confirm($restaurant, $request->user(), $action, $membership, $binding, $input);
        } catch (AuthenticationException $error) {
            return $review->withErrors(['password' => $error->getMessage()]);
        } catch (DomainException $error) {
            return $redirect->withErrors(['employment' => $error->getMessage()]);
        }
        if ($departure && $changed) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "You left {$restaurant->name}."]);
        }

        return $redirect;
    }
}
