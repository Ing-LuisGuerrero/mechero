<?php

namespace App\Http\Controllers;

use App\Enums\ReactivationAction;
use App\Exceptions\ReactivationAttemptConflict;
use App\Exceptions\ReactivationChanged;
use App\Models\Team;
use App\Services\EmployeeReactivations;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReactivationController extends Controller
{
    public function __construct(private EmployeeReactivations $reactivations) {}

    public function edit(Request $request, Team $current_team, int $membership): Response
    {
        return Inertia::render('reactivation', $this->reactivations->prepare($current_team, $request->user(), $membership));
    }

    public function update(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::enum(ReactivationAction::class)],
            'revision' => 'required|string|size:64',
            'attempt' => 'required|uuid',
            'roles' => 'required_if:action,send,replace|array|list|min:1',
            'roles.*' => 'integer|min:1|distinct',
        ]);
        $action = ReactivationAction::from($data['action']);
        $roleIds = array_map('intval', array_values($data['roles'] ?? []));
        $back = to_route('reactivation.edit', [$current_team, $membership]);
        try {
            $this->reactivations->manage($current_team, $request->user(), $membership, $action, $data['revision'], $data['attempt'], $roleIds);
        } catch (ReactivationAttemptConflict) {
            abort(409);
        } catch (ReactivationChanged $error) {
            return $back->withErrors(['request' => $error->getMessage()]);
        } catch (DomainException $error) {
            return $back->withErrors(['roles' => $error->getMessage()]);
        }
        Inertia::flash('reactivation', match ($action) {
            ReactivationAction::Send => 'Request sent.',
            ReactivationAction::Resend => 'Request resent.',
            ReactivationAction::Replace => 'Roles updated. The employee must review them again.',
            ReactivationAction::Cancel => 'Request cancelled.',
        });

        return $back;
    }
}
