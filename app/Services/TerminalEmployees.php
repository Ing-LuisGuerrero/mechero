<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class TerminalEmployees
{
    public function __construct(private DatabaseClock $clock, private EffectivePermissions $permissions, private ServicePinRetries $retries) {}

    /** @return list<array{name: string, selection: string}> */
    public function names(Team $restaurant, #[SensitiveParameter] string $credential): array
    {
        return DB::transaction(function () use ($restaurant, $credential) {
            [$current, $device, $branch] = $this->context($restaurant, $credential);
            $versions = DB::table('service_entry_versions')->where('branch_id', $branch->id)->pluck('version', 'membership_id');
            $names = $this->permissions->serviceEmployees($current, $branch)->map(fn (Membership $member) => [
                'name' => $member->user->name, 'selection' => $this->selection($member, $device, $branch, $versions->get($member->id)),
            ])->sortBy('name')->all();
            abort_unless($device->status($this->clock->now()) === 'authorized', 403);

            return array_values($names);
        });
    }

    /**
     * The verifier checks only this employee's restaurant PIN. This does not issue a session.
     *
     * @param  Closure(Team, User, Membership): ?bool  $verify
     */
    public function verifySelection(Team $restaurant, #[SensitiveParameter] string $credential, string $selection, Closure $verify): ?User
    {
        return DB::transaction(function () use ($restaurant, $credential, $selection, $verify) {
            [$current, $device, $branch] = $this->context($restaurant, $credential);
            $versions = DB::table('service_entry_versions')->where('branch_id', $branch->id)->pluck('version', 'membership_id');
            $member = $current->memberships()->where('status', EmploymentStatus::Active)
                ->get()->first(fn (Membership $member) => hash_equals($this->selection($member, $device, $branch, $versions->get($member->id)), $selection));
            if (! $member) {
                return null;
            }
            $employee = $member->user;
            $valid = $this->retries->attempt($current, $branch, $employee, function () use ($device, $verify, $current, $employee, $member) {
                abort_unless($device->status($this->clock->now()) === 'authorized', 403);

                return $verify($current, $employee, $member);
            });

            return $valid && $device->status($this->clock->now()) === 'authorized' ? $employee : null;
        });
    }

    /** @return array{Team, ServiceTerminal, Branch} */
    public function context(Team $restaurant, #[SensitiveParameter] string $credential, bool $write = false): array
    {
        $current = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')->sharedLock()->find($restaurant->id);
        abort_unless($current && $credential !== '', 403);
        $device = ServiceTerminal::query()->where('credential_hash', hash('sha256', $credential))
            ->whereIn('branch_id', $current->branches()->select('id'))->lock($write)->first();
        abort_unless($device && $device->status($this->clock->now()) === 'authorized', 403);
        $branch = $current->branches()->where('is_active', true)->whereNull('closed_at')->sharedLock()->find($device->branch_id);
        abort_unless($branch !== null, 403);

        return [$current, $device, $branch];
    }

    private function selection(Membership $member, ServiceTerminal $device, Branch $branch, ?string $version): string
    {
        return hash_hmac('sha256', json_encode([
            $device->id, $device->credential_hash, $device->branch_id, $device->screen_version, $branch->terminal_version,
            $member->id, $member->service_employment_version, $version,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
