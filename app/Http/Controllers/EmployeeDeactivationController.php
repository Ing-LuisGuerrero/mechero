<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentStatus;
use App\Models\EmployeeInvitation;
use App\Models\Membership;
use App\Models\Team;
use App\Services\DatabaseClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** EnsureDashboardAccess verifies active ownership and locks the restaurant through commit. */
class EmployeeDeactivationController extends Controller
{
    public function __construct(private DatabaseClock $clock) {}

    public function review(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $target = $this->target($current_team, $membership);
        if ($target->status !== EmploymentStatus::Active) {
            return to_route('employees', $current_team)->withErrors(['deactivation' => 'This employee is no longer active.']);
        }

        return Inertia::render('deactivation', ['employee' => $this->preview($current_team, $target, $request->attributes->get('dashboard')['binding'], (string) Str::uuid())]);
    }

    public function store(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $target = $this->target($current_team, $membership);
        // Do not flash the private reason to the shared account session on validation errors.
        $validator = Validator::make($request->only('attempt', 'revision', 'confirmed', 'reason'), [
            'attempt' => 'required|uuid', 'revision' => 'required|string|size:64',
            'confirmed' => 'accepted', 'reason' => 'nullable|string|max:1000',
        ]);
        if ($validator->fails()) {
            return to_route('deactivation.review', [$current_team, $membership])->withErrors($validator);
        }
        $data = $validator->validated();
        $redirect = to_route('employees', $current_team);
        $previous = DB::table('employee_deactivations')->where('attempt', $data['attempt'])->first();
        if ($previous) {
            abort_unless($previous->membership_id === $membership && hash_equals($previous->revision, $data['revision']), 403);

            return $redirect;
        }
        $preview = $this->preview($current_team, $target, $request->attributes->get('dashboard')['binding'], $data['attempt']);
        if ($target->status !== EmploymentStatus::Active || ! hash_equals($preview['revision'], $data['revision'])) {
            return $redirect->withErrors(['deactivation' => 'The employee or pending invitations changed. Review the employee again.']);
        }

        $target->status = EmploymentStatus::Inactive;
        $target->dashboard_entry_version++;
        $target->save();
        DB::table('role_delegations')->where('restaurant_id', $current_team->id)->where('membership_id', $membership)->delete();
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        DB::table('employee_deactivations')->insert([
            'restaurant_id' => $current_team->id, 'membership_id' => $membership,
            'attempt' => $data['attempt'], 'revision' => $data['revision'],
            'reason' => isset($data['reason']) ? Crypt::encryptString($data['reason']) : null,
            'created_at' => $now, 'deliver_at' => $now,
        ]);

        return $redirect;
    }

    private function target(Team $restaurant, int $id): Membership
    {
        $target = $restaurant->memberships()->with('user:id,name')->findOrFail($id);
        abort_if($target->user_id === $restaurant->owner_id, 403);

        return $target;
    }

    /** @return array{membership: int, name: string, pending: int, attempt: string, revision: string} */
    private function preview(Team $restaurant, Membership $target, string $binding, string $attempt): array
    {
        $offers = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('authorizer_id', $target->user_id)
            ->where('status', 'pending')->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'))
            ->orderBy('id')->pluck('revision', 'id');
        $state = ['deactivate', $binding, $attempt, $restaurant->id, $restaurant->name, $restaurant->owner_id,
            $target->id, $target->user_id, $target->user->name, $target->status, $target->dashboard_entry_version, $offers];

        return ['membership' => $target->id, 'name' => $target->user->name, 'pending' => $offers->count(),
            'attempt' => $attempt, 'revision' => hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key'))];
    }
}
