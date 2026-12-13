<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentStatus;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\Team;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\EmployeeAccessDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** Dashboard holds the restaurant lock and checks active ownership before either action. */
class ReactivationController extends Controller
{
    public function __construct(private DatabaseClock $clock, private EffectivePermissions $permissions) {}

    public function edit(Request $request, Team $current_team, int $membership, EmployeeAccessDirectory $directory): Response
    {
        $member = $this->target($current_team, $membership);
        $last = EmployeeReactivation::query()->where('membership_id', $membership)->latest('id')->first();
        $now = $this->clock->now();
        $status = $last?->currentStatus($current_team, $now);
        // Keep the last request in the revision so an old send form cannot become valid again.
        $visible = $last?->isVisibleAt($now);

        return Inertia::render('reactivation', [
            'employee' => $member->user->name, 'membership' => $membership, 'previous' => $this->previous($member),
            'catalog' => $directory->catalog($current_team, $request->user())['roles'],
            'closedBranchIds' => $current_team->closedBranchIds(),
            'status' => $visible ? $status : null, 'pending' => $status === 'pending' ? $last->only('role_ids', 'expires_at', 'needs_replacement') : null,
            'revision' => $this->revision($member, $last, $status), 'attempt' => (string) Str::uuid(),
        ]);
    }

    public function update(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $member = $this->target($current_team, $membership);
        $data = $request->validate(['action' => 'required|in:send,replace,resend,cancel', 'revision' => 'required|string|size:64', 'attempt' => 'required|uuid',
            'roles' => 'required_if:action,send,replace|array|list|min:1', 'roles.*' => 'integer|min:1|distinct']);
        $back = to_route('reactivation.edit', [$current_team, $membership]);
        $last = EmployeeReactivation::query()->where('membership_id', $membership)->latest('id')->first();
        $now = $this->clock->now();
        $status = $last?->currentStatus($current_team, $now);
        $action = $data['action'];
        $needsPending = $action !== 'send';
        if (! hash_equals($this->revision($member, $last, $status), $data['revision']) || $needsPending !== ($status === 'pending')) {
            return $back->withErrors(['request' => 'This request changed. Review its current status.']);
        }
        if ($action === 'send') {
            if ($last && $last->status === 'pending') {
                $last->status = $status;
                $last->save();
            }
            $offer = new EmployeeReactivation;
            $offer->membership_id = $membership;
            $offer->restaurant_id = $current_team->id;
            $offer->employee_id = $member->user_id;
            $offer->owner_id = $current_team->owner_id;
            $offer->previous_roles = $this->previous($member);
            $offer->expires_at = $now->addDays(3);
        } else {
            $offer = $last;
        }
        if ($action === 'cancel') {
            $offer->status = 'cancelled';
        } else {
            if ($action !== 'resend') {
                $ids = array_map('intval', $data['roles']);
                sort($ids);
                if ($action === 'replace') {
                    if ($ids === $offer->role_ids) {
                        return $back->withErrors(['roles' => 'Select a different set or resend the existing request.']);
                    }
                    $offer->revision++;
                    $offer->needs_replacement = false;
                }
                $offer->role_ids = $ids;
            }
            if (! $offer->selectableRoles($current_team, $this->permissions)) {
                return $back->withErrors(['roles' => 'Choose roles with available scopes in this restaurant.']);
            }
        }
        $offer->save();
        if ($action === 'send' || $action === 'resend') {
            $offer->notice($action, $data['attempt'], $now);
        }
        Inertia::flash('reactivation', match ($action) {
            'send' => 'Request sent.', 'resend' => 'Request resent.', 'replace' => 'Roles updated. The employee must review them again.', 'cancel' => 'Request cancelled.',
            default => throw new \LogicException('Unknown reactivation action.'),
        });

        return $back;
    }

    private function target(Team $restaurant, int $id): Membership
    {
        abort_if($restaurant->withdrawn_at !== null, 403);

        return $restaurant->memberships()->where('status', EmploymentStatus::Inactive)->where('user_id', '!=', $restaurant->owner_id)->findOrFail($id);
    }

    /** @return list<int> */
    private function previous(Membership $member): array
    {
        return array_values(DB::table('role_assignments')->where('membership_id', $member->id)->orderBy('role_snapshot_id')->pluck('role_snapshot_id')->all());
    }

    private function revision(Membership $member, ?EmployeeReactivation $last, ?string $status): string
    {
        return hash_hmac('sha256', json_encode([$member->id, $member->user_id, $member->dashboard_entry_version, $this->previous($member), $last?->id, $last?->revision, $status], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
