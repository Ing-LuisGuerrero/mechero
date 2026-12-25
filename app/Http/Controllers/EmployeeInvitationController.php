<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\EmployeeInvitations;
use App\Services\RoleAdministration;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeInvitationController extends Controller
{
    public function __construct(private EmployeeInvitations $invitations) {}

    public function index(Request $request, Team $current_team, RoleAdministration $roles): Response
    {
        return Inertia::render('employee-invitations', $roles->reviewInvitations($current_team, $request->user()));
    }

    public function store(Request $request, Team $current_team): RedirectResponse
    {
        $redirect = to_route('employee-invitations.index', $current_team);
        try {
            $data = $request->validate(['email' => 'required|string', 'role' => 'required|integer|min:1', 'attempt' => 'required|string']);
            $this->invitations->issue($current_team, $request->user(), $data['email'], $data['role'], $data['attempt']);
        } catch (ValidationException $error) {
            return $redirect->withErrors($error->errors());
        } catch (DomainException $error) {
            return $redirect->withErrors(['invitation' => $error->getMessage()]);
        }
        Inertia::flash('invitation', 'Invitation created.');

        return $redirect;
    }

    public function manage(Request $request, Team $current_team, int $invitation): RedirectResponse
    {
        $actor = $request->user();
        $redirect = to_route($request->attributes->get('dashboard')['invitations'] ? 'employee-invitations.index' : 'dashboard', $current_team);
        try {
            $data = $request->validate(['revision' => 'required|integer|min:1']);
            $revision = $data['revision'];
            if ($request->routeIs('employee-invitations.replace')) {
                $role = $request->validate(['role' => 'required|integer|min:1'])['role'];
                $status = $this->invitations->replaceRole($current_team, $actor, $invitation, $revision, $role);
                $message = 'Role changed. The deadline is unchanged.';
            } elseif ($request->routeIs('employee-invitations.resend')) {
                $attempt = $request->validate(['attempt' => 'required|string'])['attempt'];
                $status = $this->invitations->resend($current_team, $actor, $invitation, $revision, $attempt);
                $message = 'Resend requested. The deadline is unchanged.';
            } else {
                $status = $this->invitations->cancel($current_team, $actor, $invitation, $revision);
                $message = 'Invitation cancelled.';
            }
        } catch (ValidationException $error) {
            return $redirect->withErrors($error->errors());
        } catch (DomainException $error) {
            return $redirect->withErrors(['invitation' => $error->getMessage()]);
        }
        if ($status !== ($request->routeIs('employee-invitations.cancel') ? 'cancelled' : 'pending')) {
            return $redirect->withErrors(['invitation' => "This invitation is already {$status}."]);
        }
        Inertia::flash('invitation', $message);

        return $redirect;
    }
}
