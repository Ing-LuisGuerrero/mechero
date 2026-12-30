<?php

namespace App\Services;

use App\Data\ApprovalInput;
use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ServiceApprovers
{
    public function __construct(
        private EffectivePermissions $permissions,
        private ServicePinRetries $retries,
        private ServicePinStore $pins,
        private DatabaseClock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function choices(Team $restaurant, Branch $branch, Membership $requester, string $approval, string $device): array
    {
        [$employees, $reason, $retryAfter] = $this->eligible($restaurant, $branch, $requester, $approval);
        if (! $employees) {
            return ['candidates' => [], 'unavailable' => $reason, 'retryAfter' => $retryAfter];
        }

        $recent = DB::table('service_approvals')->where('branch_id', $branch->id)->where('device_hash', $device)
            ->whereNotNull('approved_by')->groupBy('approved_by')->selectRaw('approved_by, MAX(approved_at) AS latest')
            ->pluck('latest', 'approved_by');
        uasort($employees, fn (Membership $a, Membership $b) => ($recent->get($b->id) <=> $recent->get($a->id))
            ?: strnatcasecmp($a->user->name, $b->user->name));
        $displayName = fn (Membership $employee) => Str::lower(Str::squish($employee->user->name));
        $names = collect($employees)->countBy($displayName);
        $candidates = [];
        foreach ($employees as $selection => $employee) {
            $candidates[] = [
                'selection' => $selection, 'name' => $employee->user->name,
                ...($names[$displayName($employee)] > 1 ? ['employeeNumber' => $employee->id] : []),
            ];
        }

        return ['candidates' => $candidates];
    }

    /** The requester keeps the session. Only the selected employee's own PIN can satisfy this review. */
    public function verify(Team $restaurant, Branch $branch, Membership $requester, ApprovalInput $input, CarbonImmutable $deadline): ?Membership
    {
        [$employees] = $this->eligible($restaurant, $branch, $requester, $input->approval);
        $employee = $employees[$input->selection] ?? null;
        if (! $employee) {
            return null;
        }

        $valid = $this->retries->attempt($restaurant, $branch, $employee->user, function () use ($branch, $employee, $input, $deadline) {
            // A PIN replacement or profile rename can commit while we wait for the employment lock.
            $version = $this->pins->currentVersion($employee);
            $employee->load('user:id,name');
            $authority = DB::table('guest_approver_versions')->where('branch_id', $branch->id)->where('membership_id', $employee->id)->value('version');
            if (! $version || $input->selection !== $this->selection($input->approval, $employee, $version, $authority)
                || $this->clock->now()->gte($deadline)) {
                return null;
            }

            return $this->pins->verify($employee, (string) $input->pin);
        });

        return $valid ? $employee : null;
    }

    /** @return array{array<string, Membership>, ?string, ?int} */
    private function eligible(Team $restaurant, Branch $branch, Membership $requester, string $approval): array
    {
        $members = $this->permissions->serviceEmployees($restaurant, $branch, AccessPermission::ApproveGuestUpdates)
            ->reject(fn (Membership $employee) => $employee->user_id === $requester->user_id);
        if ($members->isEmpty()) {
            return [[], 'authority', null];
        }
        $versions = $this->pins->availableVersions($members->modelKeys());
        if (! $versions) {
            return [[], 'pin', null];
        }

        $authority = DB::table('guest_approver_versions')->where('branch_id', $branch->id)
            ->whereIn('membership_id', array_keys($versions))->pluck('version', 'membership_id');
        $pauses = DB::table('service_pin_retries')->whereIn('membership_id', array_keys($versions))->whereNotNull('paused_until')
            ->pluck('paused_until', 'membership_id');
        $now = $this->clock->now();
        $earliest = null;
        $choices = [];
        foreach ($members as $member) {
            if (! isset($versions[$member->id])) {
                continue;
            }
            $pause = $pauses->get($member->id);
            if ($pause && ($until = CarbonImmutable::parse($pause, 'UTC'))->gt($now)) {
                $earliest = $earliest?->min($until) ?? $until;

                continue;
            }
            $choices[$this->selection($approval, $member, $versions[$member->id], $authority->get($member->id))] = $member;
        }

        return [$choices, $choices ? null : 'paused', $earliest ? (int) ceil($now->diffInSeconds($earliest)) : null];
    }

    private function selection(string $approval, Membership $member, string $pinVersion, ?string $authority): string
    {
        return hash_hmac('sha256', json_encode([
            $approval, $member->id, $member->user_id, $member->user->name, $member->service_employment_version,
            $authority, $pinVersion,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
