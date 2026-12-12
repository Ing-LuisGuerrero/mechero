<?php

namespace App\Http\Controllers;

use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Services\EffectivePermissions;
use App\Services\EmployeeAccessDirectory;
use App\Services\RoleAdministration;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DelegationController extends Controller
{
    public function __construct(private RoleAdministration $roles, private EffectivePermissions $permissions) {}

    public function edit(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $target = $current_team->memberships()->whereNotNull('user_id')->findOrFail($membership)->user;
        try {
            $list = $this->roles->delegationList($current_team, $request->user('dashboard'), $target);
        } catch (DomainException) {
            return to_route('employees', $current_team);
        }

        $selected = array_column($list['roles'], 'id');
        $closed = $current_team->closedBranchIds();
        $choices = [];
        foreach (RoleSnapshot::query()->where('restaurant_id', $current_team->id)->orderBy('id')->get() as $role) {
            $protected = $this->permissions->grantsPersonnelAdministration($role->grants);
            if ($protected && ! in_array($role->id, $selected, true)) {
                continue;
            }
            $choices[] = [
                'id' => $role->id, 'name' => $role->name, 'template' => $role->template->value,
                'grants' => EmployeeAccessDirectory::grantView($role->grants, $list['branches']),
                'protected' => $protected,
                'removalOnly' => ! $protected && $role->namesClosedBranch($closed),
            ];
        }

        return Inertia::render('delegation', [
            'administrator' => $list['administrator'], 'revision' => $list['revision'],
            'selected' => $selected, 'roles' => $choices,
        ]);
    }

    public function update(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $target = $current_team->memberships()->whereNotNull('user_id')->findOrFail($membership)->user;
        $data = $request->validate([
            'revision' => ['required', 'string', 'size:64'],
            'roles' => ['present', 'list'],
            'roles.*' => ['integer:strict', 'min:1', 'distinct'],
        ]);
        $redirect = to_route('delegation.edit', [$current_team, $membership]);
        $roles = RoleSnapshot::query()->where('restaurant_id', $current_team->id)->whereIn('id', $data['roles'])->get();
        if ($roles->contains(fn (RoleSnapshot $role) => $this->permissions->grantsPersonnelAdministration($role->grants))) {
            return $redirect->withErrors(['roles' => 'Only the owner can grant employee administration.']);
        }
        try {
            $this->roles->setDelegationList($current_team, $request->user('dashboard'), $target, $data['roles'], $data['revision']);
        } catch (DomainException $error) {
            if ($target->id === $current_team->owner_id || ! $this->permissions->isPersonnelAdministrator($current_team, $target)) {
                return to_route('employees', $current_team)->withErrors(['delegation' => 'This employee is no longer eligible for a delegation list. No changes were saved.']);
            }

            return $redirect->withErrors(['roles' => $error->getMessage()]);
        }

        Inertia::flash('delegationSaved', $membership);

        return $redirect;
    }
}
