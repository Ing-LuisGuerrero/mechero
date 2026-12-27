<?php

namespace App\Services;

use App\Data\OrderInput;
use App\Data\Seating;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

final class TerminalSessions
{
    public function __construct(private TerminalEmployees $employees, private ServicePinStore $pins, private EffectivePermissions $permissions, private DatabaseClock $clock, private ServiceWorkspace $workspace, private BillOrders $orders) {}

    /** A rejected PIN returns normally so the shared failure count commits. */
    public function unlock(Team $restaurant, #[SensitiveParameter] string $credential, string $selection, #[SensitiveParameter] string $pin): bool
    {
        return DB::transaction(function () use ($restaurant, $credential, $selection, $pin) {
            // The device lock also serializes the first unlock when no session row exists.
            [$current, $device, $branch] = $this->employees->context($restaurant, $credential, true);
            abort_if(DB::table('terminal_employee_sessions')->where('terminal_id', $device->id)->exists(), 409);
            $actor = $this->employees->verifySelection($current, $credential, $selection,
                fn (Team $team, User $user, Membership $membership) => $this->pins->verify($membership, $pin));
            if (! $actor) {
                return false;
            }
            $member = $current->memberships()->where('user_id', $actor->id)->sole();
            $device->screen_version = (string) Str::uuid();
            $device->save();
            $binding = $this->binding($member, $actor, $device, $branch);
            $now = $this->clock->now();
            abort_unless($binding && $device->status($now) === 'authorized', 403);
            DB::table('terminal_employee_sessions')->insert([
                'terminal_id' => $device->id, 'membership_id' => $member->id, 'binding' => $binding,
                'idle_expires_at' => $now->addMinutes(2)->format('Y-m-d H:i:s.u'),
                'absolute_expires_at' => $now->addHours(12)->format('Y-m-d H:i:s.u'),
            ]);

            return true;
        });
    }

    public function lock(Team $restaurant, #[SensitiveParameter] string $credential, string $screen): void
    {
        DB::transaction(function () use ($restaurant, $credential, $screen) {
            [, $device] = $this->employees->context($restaurant, $credential, true);
            abort_unless($device->screen_version === $screen, 409);
            DB::table('terminal_employee_sessions')->where('terminal_id', $device->id)->delete();
        });
    }

    /**
     * Automatic order retries must match the screen version without renewing the idle deadline.
     *
     * @param  list<string>|null  $stations
     * @return array{branch: string, restaurant: string, actor: array<string, mixed>|null, names: list<array{name: string, selection: string}>}
     */
    public function screen(Team $restaurant, #[SensitiveParameter] string $credential, ?string $activity = null, ?Seating $seating = null, ?OrderInput $order = null, bool $automaticRetry = false, ?array $stations = null, ?int $historyVisit = null): array
    {
        abort_if(($seating || $order || $stations !== null || $historyVisit !== null) && ! $activity, 409);

        return DB::transaction(function () use ($restaurant, $credential, $activity, $seating, $order, $automaticRetry, $stations, $historyVisit) {
            [$current, $device, $branch] = $this->employees->context($restaurant, $credential, true);
            $context = ['branch' => $branch->label(), 'restaurant' => $current->name];
            $query = DB::table('terminal_employee_sessions')->where('terminal_id', $device->id);
            $session = (clone $query)->lockForUpdate()->first();
            if ($activity !== null) {
                abort_unless($session && $device->screen_version === $activity, 409);
            }
            if ($session && $device->screen_version) {
                $member = $current->memberships()->whereKey($session->membership_id)->sharedLock()->first();
                $actor = $member?->user;
                $valid = $member && $actor && $this->permissions->hasAvailableServiceAccess($current, $actor, $branch)
                    && $session->binding === $this->binding($member, $actor, $device, $branch);
                $now = $this->clock->now();
                abort_unless($device->status($now) === 'authorized', 403);
                $absolute = CarbonImmutable::parse($session->absolute_expires_at, 'UTC')->min($device->expiresAt());
                $deadline = CarbonImmutable::parse($session->idle_expires_at, 'UTC')->min($absolute);
                if ($valid && $now->lt($deadline)) {
                    if ($stations !== null) {
                        return $context + ['names' => [], 'actor' => ['tickets' => $this->workspace->tickets($current, $actor, $branch, $stations)]];
                    }
                    if ($historyVisit !== null) {
                        return $context + ['names' => [], 'actor' => ['history' => $this->workspace->history($current, $actor, $branch, $historyVisit)]];
                    }
                    if ($activity !== null && ! $automaticRetry) {
                        $deadline = $now->addMinutes(2)->min($absolute);
                        $query->update(['idle_expires_at' => $deadline->format('Y-m-d H:i:s.u')]);
                    }

                    return $context + ['names' => [], 'actor' => [
                        'name' => $actor->name,
                        'screen' => $device->screen_version,
                        'remaining' => (int) $now->diffInMilliseconds($deadline),
                        ...($order ? ['orders' => $this->orders->handle($current, $actor, $branch, $order)] : []),
                        ...($seating ? $this->workspace->saveSeating($current, $actor, $branch, $seating)
                            : $this->workspace->sections($current, $actor, $branch)),
                    ]];
                }
                $query->delete();
            }

            return $context + ['actor' => null, 'names' => $this->employees->names($current, $credential)];
        }, attempts: 5);
    }

    private function binding(Membership $member, User $actor, ServiceTerminal $device, Branch $branch): ?string
    {
        $pin = DB::table('service_pins')->where('membership_id', $member->id)->where('invalidated', false)->sharedLock()->value('version');
        if (! $pin) {
            return null;
        }
        $entry = DB::table('service_entry_versions')->where('branch_id', $branch->id)->where('membership_id', $member->id)->value('version');

        return hash('sha256', json_encode([$device->credential_hash, $device->screen_version, $branch->id, $branch->terminal_version,
            $member->id, $member->service_employment_version, $actor->id, $actor->employee_session_version, $entry, $pin], JSON_THROW_ON_ERROR));
    }
}
