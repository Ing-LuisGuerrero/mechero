<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentStatus;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\Team;
use App\Services\AccountSecondFactor;
use App\Services\DatabaseClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** EnsureDashboardAccess verifies active ownership and locks the restaurant through commit. */
class EmployeeLifecycleController extends Controller
{
    public function __construct(private DatabaseClock $clock, private AccountSecondFactor $secondFactor) {}

    public function review(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $target = $this->target($current_team, $membership);
        $terminate = $request->routeIs('termination.review');
        if (! $this->eligible($target, $terminate)) {
            return to_route('employees', $current_team)->withErrors(['employment' => 'This employment is no longer eligible for that change.']);
        }

        return Inertia::render('employment-change', [
            'employee' => $this->preview($current_team, $target, $request->attributes->get('dashboard')['binding'], (string) Str::uuid(), $terminate),
            'terminate' => $terminate,
            'requiresMfa' => $terminate && $request->user()->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    public function store(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $target = $this->target($current_team, $membership);
        $terminate = $request->routeIs('termination.store');
        $event = $terminate ? 'terminated' : 'deactivated';
        $review = $terminate ? 'termination.review' : 'deactivation.review';
        // Never flash credentials or the private reason to the shared account session.
        $validator = Validator::make($request->all(), [
            'attempt' => 'required|uuid', 'revision' => 'required|string|size:64',
            'confirmed' => 'accepted', 'reason' => 'nullable|string|max:1000',
        ] + ($terminate ? [
            'password' => 'required|string',
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/', 'prohibits:recovery_code'],
            'recovery_code' => 'nullable|string|max:255|prohibits:code',
        ] : []));
        if ($validator->fails()) {
            return to_route($review, [$current_team, $membership])->withErrors($validator);
        }
        $data = $validator->validated();
        $redirect = to_route('employees', $current_team);
        $previous = DB::table('employment_changes')->where('attempt', $data['attempt'])->first();
        if ($previous) {
            abort_unless($previous->membership_id === $membership && $previous->event === $event && hash_equals($previous->revision, $data['revision']), 403);

            return $redirect;
        }
        $preview = $this->preview($current_team, $target, $request->attributes->get('dashboard')['binding'], $data['attempt'], $terminate);
        if (! $this->eligible($target, $terminate) || ! hash_equals($preview['revision'], $data['revision'])) {
            return $redirect->withErrors(['employment' => 'The employee or pending requests changed. Review the employee again.']);
        }

        if ($terminate) {
            $owner = $request->user();
            $key = 'termination:'.$owner->id;
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return to_route($review, [$current_team, $membership])->withErrors(['password' => 'Too many attempts. Try again in a minute.']);
            }
            try {
                if (! Hash::check($data['password'], $owner->password)) {
                    throw new AuthorizationException;
                }
                $this->secondFactor->verify($owner, $data['code'] ?? null, $data['recovery_code'] ?? null);
            } catch (AuthorizationException) {
                RateLimiter::hit($key);

                return to_route($review, [$current_team, $membership])->withErrors(['password' => 'Could not verify your account. Check your credentials and try again.']);
            }
            $expires = $this->clock->now()->addMinutes(5);
        }

        $target->status = $terminate ? EmploymentStatus::Terminated : EmploymentStatus::Inactive;
        $target->dashboard_entry_version++;
        $target->save();
        DB::table('role_delegations')->where('restaurant_id', $current_team->id)->where('membership_id', $membership)->delete();
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        DB::table('employment_changes')->insert([
            'event' => $event,
            'restaurant_id' => $current_team->id, 'membership_id' => $membership,
            'attempt' => $data['attempt'], 'revision' => $data['revision'],
            'reason' => isset($data['reason']) ? Crypt::encryptString($data['reason']) : null,
            'created_at' => $now, 'deliver_at' => $now,
        ]);
        if (isset($expires) && $this->clock->now()->gte($expires)) {
            throw new AuthorizationException('Termination confirmation expired.');
        }

        return $redirect;
    }

    private function eligible(Membership $target, bool $terminate): bool
    {
        return $target->status === EmploymentStatus::Active || ($terminate && $target->status === EmploymentStatus::Inactive);
    }

    private function target(Team $restaurant, int $id): Membership
    {
        $target = $restaurant->memberships()->with('user:id,name')->findOrFail($id);
        abort_if($target->user_id === $restaurant->owner_id, 403);

        return $target;
    }

    /** @return array{membership: int, name: string, status: string, pending: int, reactivation: bool, attempt: string, revision: string} */
    private function preview(Team $restaurant, Membership $target, string $binding, string $attempt, bool $terminate): array
    {
        $offers = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('authorizer_id', $target->user_id)
            ->where('status', 'pending')->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'))
            ->orderBy('id')->pluck('revision', 'id');
        $reactivation = $terminate ? EmployeeReactivation::query()->where('membership_id', $target->id)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'))->first(['id', 'revision']) : null;
        $state = [$terminate ? 'terminate' : 'deactivate', $binding, $attempt, $restaurant->id, $restaurant->name, $restaurant->owner_id,
            $target->id, $target->user_id, $target->user->name, $target->status, $target->dashboard_entry_version, $offers, $reactivation];

        return ['membership' => $target->id, 'name' => $target->user->name, 'status' => $target->status->value, 'pending' => $offers->count(),
            'reactivation' => $reactivation !== null,
            'attempt' => $attempt, 'revision' => hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key'))];
    }
}
