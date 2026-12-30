<?php

namespace App\Http\Controllers;

use App\Exceptions\InactiveEmployment;
use App\Models\Team;
use App\Services\RoleAdministration;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class RoleAssignmentController extends Controller
{
    public function __construct(private RoleAdministration $roles) {}

    public function edit(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        try {
            $review = $this->roles->reviewAssignments($current_team, $request->user(), $membership);
        } catch (InactiveEmployment) {
            return to_route('employees', $current_team);
        }

        return Inertia::render('assignments', $review);
    }

    public function change(Request $request, Team $current_team, int $membership, int $role): RedirectResponse
    {
        $review = Validator::make($request->all(), ['revision' => 'required|string|size:64']);
        $redirect = to_route('assignments.edit', [$current_team, $membership]);
        $assign = $request->routeIs('assignments.assign');
        try {
            $this->roles->confirmAssignment(
                $current_team, $request->user(), $membership, $role, $assign,
                $review->passes() ? $review->validated()['revision'] : null,
            );
        } catch (InactiveEmployment $error) {
            return to_route('employees', $current_team)->withErrors(['assignment' => $error->getMessage()]);
        } catch (DomainException $error) {
            return $redirect->withErrors(['assignment' => $error->getMessage()]);
        }
        Inertia::flash($assign ? 'roleAssigned' : 'roleRemoved', $membership);

        return $redirect;
    }
}
