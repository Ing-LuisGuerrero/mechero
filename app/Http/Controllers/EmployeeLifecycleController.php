<?php

namespace App\Http\Controllers;

use App\Enums\EmploymentStatus;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Services\AccountSecondFactor;
use App\Services\DatabaseClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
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

/** Owner actions run under EnsureDashboardAccess. Personal departure locks the account before the restaurant. */
class EmployeeLifecycleController extends Controller
{
    public function __construct(private DatabaseClock $clock, private AccountSecondFactor $secondFactor) {}

    public function note(Request $request, Team $current_team, int $membership): JsonResponse
    {
        abort_unless($current_team->owner_id === $request->user()->id, 403);
        $target = $this->target($current_team, $membership);
        abort_if($target->status === EmploymentStatus::Active, 404);

        // Never fall back to a previous note when the latest change has none.
        $change = DB::table('employment_changes')->where('restaurant_id', $current_team->id)
            ->where('membership_id', $membership)->latest('id')->first();
        if ($change === null || $change->reason === null || ($change->retention_ends_at !== null
            && $this->clock->now()->greaterThanOrEqualTo($change->retention_ends_at))) {
            return response()->json(['note' => null]);
        }

        return response()->json(['note' => Crypt::decryptString($change->reason)]);
    }

    public function review(Request $request, Team $current_team, int $membership): Response|RedirectResponse
    {
        $target = $this->target($current_team, $membership);
        $terminate = $request->routeIs('termination.review');
        if (! $this->eligible($target, $terminate)) {
            return to_route('employees', $current_team)->withErrors(['employment' => 'This employment is no longer eligible for that change.']);
        }

        return Inertia::render('employment-change', [
            'employee' => $this->preview($current_team, $target, $request->user(), $request->attributes->get('dashboard')['binding'], (string) Str::uuid(), $terminate),
            'terminate' => $terminate,
            'requiresMfa' => $terminate && $request->user()->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    public function store(Request $request, Team $current_team, int $membership): RedirectResponse
    {
        $target = $this->target($current_team, $membership);

        return $this->confirm($request, $current_team, $target, $request->user(), $request->attributes->get('dashboard')['binding']);
    }

    public function reviewDeparture(Request $request, Team $restaurant): Response|RedirectResponse
    {
        $actor = User::query()->findOrFail($request->user()->id);
        $target = $this->ownEmployment($restaurant, $actor);
        if ($target->status === EmploymentStatus::Terminated) {
            return to_route('teams.index');
        }
        Inertia::encryptHistory();

        return Inertia::render('settings/departure', [
            'restaurant' => $restaurant->only('name', 'slug'),
            'employee' => $this->preview($restaurant, $target, $actor, 'departure:'.$request->session()->getId(), (string) Str::uuid(), true),
            'requiresMfa' => $actor->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    public function leave(Request $request, Team $restaurant): RedirectResponse
    {
        return DB::transaction(function () use ($request, $restaurant) {
            $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->hasVerifiedEmail(), 403);
            $current = Team::query()->lockForUpdate()->findOrFail($restaurant->id);

            return $this->confirm($request, $current, $this->ownEmployment($current, $actor), $actor, 'departure:'.$request->session()->getId());
        });
    }

    private function ownEmployment(Team $restaurant, User $actor): Membership
    {
        abort_if($restaurant->is_personal || $restaurant->owner_id === $actor->id, 403);
        $member = $restaurant->memberships()->where('user_id', $actor->id)->first();
        abort_if($member === null, 403);

        return $member;
    }

    private function confirm(Request $request, Team $current_team, Membership $target, User $actor, string $binding): RedirectResponse
    {
        $membership = $target->id;
        $departure = $request->routeIs('teams.leave');
        $terminate = $departure || $request->routeIs('termination.store');
        $event = $departure ? 'departed' : ($terminate ? 'terminated' : 'deactivated');
        $review = $departure ? to_route('teams.departure', $current_team) : to_route($terminate ? 'termination.review' : 'deactivation.review', [$current_team, $membership]);
        // Never flash credentials or the private reason to the shared account session.
        $validator = Validator::make($request->all(), [
            'attempt' => 'required|uuid', 'revision' => 'required|string|size:64',
            'confirmed' => 'accepted', 'reason' => $departure ? 'missing' : 'nullable|string|max:1000',
        ] + ($terminate ? [
            'password' => 'required|string',
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/', 'prohibits:recovery_code'],
            'recovery_code' => 'nullable|string|max:255|prohibits:code',
        ] : []));
        if ($validator->fails()) {
            return $review->withErrors($validator);
        }
        $data = $validator->validated();
        $redirect = $departure ? to_route('teams.index') : to_route('employees', $current_team);
        $previous = DB::table('employment_changes')->where('attempt', $data['attempt'])->first();
        if ($previous) {
            abort_unless($previous->membership_id === $membership && $previous->event === $event && hash_equals($previous->revision, $data['revision']), 403);

            return $redirect;
        }
        $preview = $this->preview($current_team, $target, $actor, $binding, $data['attempt'], $terminate);
        if (! $this->eligible($target, $terminate) || ! hash_equals($preview['revision'], $data['revision'])) {
            return $redirect->withErrors(['employment' => $departure ? 'Your employment or pending requests changed. Review your departure again.' : 'The employee or pending requests changed. Review the employee again.']);
        }

        if ($terminate) {
            $key = 'termination:'.$actor->id;
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return $review->withErrors(['password' => 'Too many attempts. Try again in a minute.']);
            }
            try {
                if (! Hash::check($data['password'], $actor->password)) {
                    throw new AuthorizationException;
                }
                $this->secondFactor->verify($actor, $data['code'] ?? null, $data['recovery_code'] ?? null);
            } catch (AuthorizationException) {
                RateLimiter::hit($key);

                return $review->withErrors(['password' => 'Could not verify your account. Check your credentials and try again.']);
            }
            $expires = $this->clock->now()->addMinutes(5);
        }

        $target->status = $terminate ? EmploymentStatus::Terminated : EmploymentStatus::Inactive;
        $target->dashboard_entry_version++;
        $target->save();
        DB::table('role_delegations')->where('restaurant_id', $current_team->id)->where('membership_id', $membership)->delete();
        $roles = DB::table('role_assignments')->where('restaurant_id', $current_team->id)
            ->where('membership_id', $membership)->orderBy('role_snapshot_id')->pluck('role_snapshot_id');
        $changedAt = $this->clock->now();
        $now = $changedAt->format('Y-m-d H:i:s.u');
        $deadline = $terminate ? $changedAt->addMonthsNoOverflow(12)->format('Y-m-d H:i:s.u') : null;
        if ($terminate) {
            // A return reuses the membership. Only open deactivations belong to this period.
            DB::table('employment_changes')->where('restaurant_id', $current_team->id)->where('membership_id', $membership)
                ->where('event', 'deactivated')->whereNull('retention_ends_at')->whereNotNull('historical_role_ids')
                ->update(['retention_ends_at' => $deadline]);
        }
        $change = DB::table('employment_changes')->insertGetId([
            'event' => $event,
            'historical_role_ids' => $roles->toJson(JSON_THROW_ON_ERROR), 'retention_ends_at' => $deadline,
            'restaurant_id' => $current_team->id, 'membership_id' => $membership,
            'attempt' => $data['attempt'], 'revision' => $data['revision'],
            'reason' => isset($data['reason']) ? Crypt::encryptString($data['reason']) : null,
            'created_at' => $now, 'deliver_at' => $now,
        ]);
        if ($departure) {
            DB::table('departure_owner_notices')->insert(['change_id' => $change, 'created_at' => $now, 'deliver_at' => $now]);
            if ($actor->isCurrentTeam($current_team)) {
                $actor->update(['current_team_id' => $actor->fallbackTeam()?->id]);
            }
        }
        if (isset($expires) && $this->clock->now()->gte($expires)) {
            throw new AuthorizationException('Termination confirmation expired.');
        }
        if ($departure) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "You left {$current_team->name}."]);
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
    private function preview(Team $restaurant, Membership $target, User $actor, string $binding, string $attempt, bool $terminate): array
    {
        $offers = EmployeeInvitation::query()->where('restaurant_id', $restaurant->id)->where('authorizer_id', $target->user_id)
            ->where('status', 'pending')->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'))
            ->orderBy('id')->pluck('revision', 'id');
        $reactivation = $terminate ? EmployeeReactivation::query()->where('membership_id', $target->id)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'))->first(['id', 'revision']) : null;
        $state = [$terminate ? 'terminate' : 'deactivate', $binding, $attempt, $restaurant->id, $restaurant->name, $restaurant->owner_id,
            $actor->id, $terminate ? $actor->loginFingerprint() : null,
            $target->id, $target->user_id, $target->user->name, $target->status, $target->dashboard_entry_version, $offers, $reactivation];

        return ['membership' => $target->id, 'name' => $target->user->name, 'status' => $target->status->value, 'pending' => $offers->count(),
            'reactivation' => $reactivation !== null,
            'attempt' => $attempt, 'revision' => hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key'))];
    }
}
