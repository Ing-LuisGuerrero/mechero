<?php

namespace App\Http\Controllers\Settings;

use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Models\EmployeeReactivation;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\EmployeeAccessDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReactivationResponseController extends Controller
{
    public function __construct(private DatabaseClock $clock, private EffectivePermissions $permissions) {}

    public function show(Request $request, int $id): Response
    {
        Inertia::encryptHistory();

        return DB::transaction(function () use ($request, $id) {
            [$restaurant,$offer] = $this->load($request, $id, false);
            $status = $offer->currentStatus($restaurant, $this->clock->now());
            $props = ['id' => $id, 'status' => $status];
            if ($status === 'pending') {
                $branches = $restaurant->branches()->pluck('name', 'id')->all();
                $roles = $offer->selectableRoles($restaurant, $this->permissions);
                $props += ['restaurant' => $restaurant->name, 'owner' => User::query()->findOrFail($offer->owner_id)->name,
                    'expires' => $offer->expires_at, 'revision' => $this->revision($offer),
                    'roles' => array_map(fn (RoleSnapshot $role) => ['id' => $role->id, 'name' => $role->name, 'template' => $role->template->value, 'grants' => EmployeeAccessDirectory::grantView($role->grants, $branches)], $roles ?? [])];
            }

            return Inertia::render('settings/reactivation', $props);
        });
    }

    public function respond(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|string|size:64', 'decision' => 'required|in:accept,decline']);

        return DB::transaction(function () use ($request, $id, $data) {
            [$restaurant,$offer] = $this->load($request, $id, true);
            $back = to_route('reactivation-response.show', $id);
            $now = $this->clock->now();
            if ($offer->currentStatus($restaurant, $now) !== 'pending') {
                return $back;
            }
            if (! hash_equals($this->revision($offer), $data['revision'])) {
                return $back->withErrors(['decision' => 'The request changed. Review all roles again.']);
            }
            $accept = $data['decision'] === 'accept';
            if ($accept) {
                $roles = $offer->selectableRoles($restaurant, $this->permissions);
                if (! $roles) {
                    return $back->withErrors(['decision' => 'The owner must update this request.']);
                }
                $member = $restaurant->memberships()->findOrFail($offer->membership_id);
                $keys = ['restaurant_id' => $restaurant->id, 'membership_id' => $member->id];
                DB::table('role_delegations')->where($keys)->delete();
                DB::table('role_assignments')->where($keys)->delete();
                DB::table('role_assignments')->insert(array_map(fn ($role) => $keys + ['role_snapshot_id' => $role->id], $roles));
                $member->dashboard_entry_version++;
                $member->status = EmploymentStatus::Active;
                $member->save();
            }
            $offer->status = $accept ? 'accepted' : 'declined';
            $offer->save();
            $offer->notice($offer->status, (string) Str::uuid(), $now);
            if ($this->clock->now()->gte($offer->expires_at)) {
                throw ValidationException::withMessages(['decision' => 'This request expired before your response was saved.']);
            }

            return $back;
        });
    }

    /** @return array{Team,EmployeeReactivation} */
    private function load(Request $request, int $id, bool $write): array
    {
        $user = User::query()->sharedLock()->findOrFail($request->user()->id);
        abort_unless($user->hasVerifiedEmail(), 403);
        $query = EmployeeReactivation::query()->where('employee_id', $user->id)->whereKey($id);
        $restaurant = Team::query()->where('is_personal', false)->where('id', (clone $query)->select('restaurant_id'))->lock($write)->firstOrFail();

        return [$restaurant, $query->visibleAt($this->clock->now())->firstOrFail()];
    }

    private function revision(EmployeeReactivation $offer): string
    {
        return hash_hmac('sha256', json_encode(['reactivation', $offer->id, $offer->employee_id, $offer->revision, $offer->role_ids], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
