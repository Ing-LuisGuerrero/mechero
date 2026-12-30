<?php

namespace App\Http\Controllers;

use App\Exceptions\IneligibleDelegationTarget;
use App\Models\Team;
use App\Services\RoleAdministration;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DelegationController extends Controller
{
    public function __construct(private RoleAdministration $roles) {}

    public function edit(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $target = $current_team->employeeForMembership($membership);
        try {
            $review = $this->roles->reviewDelegation($current_team, $request->user(), $target);
        } catch (IneligibleDelegationTarget) {
            return to_route('employees', $current_team);
        }

        return Inertia::render('delegation', $review);
    }

    public function update(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $target = $current_team->employeeForMembership($membership);
        $data = $request->validate([
            'revision' => ['required', 'string', 'size:64'],
            'roles' => ['present', 'list'],
            'roles.*' => ['integer:strict', 'min:1', 'distinct'],
        ]);
        $redirect = to_route('delegation.edit', [$current_team, $membership]);
        try {
            $this->roles->confirmDelegation($current_team, $request->user(), $target, $data['roles'], $data['revision']);
        } catch (IneligibleDelegationTarget $error) {
            return to_route('employees', $current_team)->withErrors(['delegation' => $error->getMessage()]);
        } catch (DomainException $error) {
            return $redirect->withErrors(['roles' => $error->getMessage()]);
        }

        Inertia::flash('delegationSaved', $membership);

        return $redirect;
    }
}
