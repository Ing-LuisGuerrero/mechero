<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final readonly class TerminalAdministration
{
    public function __construct(private DatabaseClock $clock, private Gate $gate, private EffectivePermissions $permissions) {}

    /**
     * DashboardAccess holds the account and restaurant locks while building the menu.
     *
     * @return list<array{id: int, name: string, view: bool, revoke: bool, authorize: bool}>
     */
    public function branches(Team $restaurant, User $actor): array
    {
        $employment = $this->permissions->activeEmployment($restaurant, $actor);
        if (! $employment) {
            return [];
        }

        $employment->load('assignedRoles');
        $gate = $this->gate->forUser($actor);
        $locations = $restaurant->branches()->orderBy('name')->orderBy('id')->get();
        $labels = Branch::labels($locations);
        $branches = [];
        foreach ($locations as $branch) {
            $view = $gate->allows('viewTerminals', [$restaurant, $branch, $employment]);
            $revoke = $gate->allows('revokeTerminals', [$restaurant, $branch, $employment]);
            $authorize = ! $restaurant->withdrawn_at && ! $branch->closed_at
                && $this->permissions->hasTerminalPermission($restaurant, $actor, $branch, AccessPermission::AuthorizeTerminals, $employment);
            if ($view || $revoke || $authorize) {
                $branches[] = ['id' => $branch->id, 'name' => $labels[$branch->id], 'view' => $view, 'revoke' => $revoke, 'authorize' => $authorize];
            }
        }

        return $branches;
    }

    /** @return list<array<string, mixed>> */
    public function forBranch(Team $restaurant, User $actor, int $branchId): array
    {
        return DB::transaction(function () use ($restaurant, $actor, $branchId) {
            [$restaurant, $actor, $branch] = $this->lockContext($restaurant, $actor, $branchId, write: false);
            $this->gate->forUser($actor)->authorize('viewTerminals', [$restaurant, $branch]);
            $now = $this->clock->now();
            $label = $branch->label();
            $terminals = [];
            foreach ($branch->terminals()->get() as $device) {
                if ($device->visibleAt($now)) {
                    $terminals[] = $this->details($device, $label, $now);
                }
            }

            return $terminals;
        });
    }

    /**
     * Only a still-authorized terminal needs a confirmation, even on a retry.
     *
     * @param  (Closure(): string)|null  $confirmedRevision  Omit for review.
     * @return array<string, mixed>
     */
    public function revocation(
        Team $restaurant, User $actor, int $branchId, int $terminalId,
        #[SensitiveParameter] string $binding, ?Closure $confirmedRevision = null,
    ): array {
        return DB::transaction(function () use ($restaurant, $actor, $branchId, $terminalId, $binding, $confirmedRevision) {
            $write = $confirmedRevision !== null;
            [$restaurant, $actor, $branch] = $this->lockContext($restaurant, $actor, $branchId, $write);
            $this->gate->forUser($actor)->authorize('revokeTerminals', [$restaurant, $branch]);
            $device = $branch->terminals()->lock($write)->findOrFail($terminalId);
            $now = $this->clock->now();
            if (! $device->visibleAt($now)) {
                throw (new ModelNotFoundException)->setModel(ServiceTerminal::class, $terminalId);
            }

            $label = $branch->label();
            $details = $this->details($device, $label, $now);
            if ($device->status($now) !== 'authorized') {
                return $details;
            }
            $revision = hash_hmac('sha256', json_encode(['revoke', $binding, $restaurant->name, $details, $device->credential_hash], JSON_THROW_ON_ERROR), config('app.key'));
            if ($confirmedRevision === null) {
                return $details + ['restaurant' => $restaurant->name, 'revision' => $revision];
            }
            if (! hash_equals($revision, $confirmedRevision())) {
                throw new DomainException('Review the terminal again.');
            }
            $device->revoke($now);

            return $this->details($device, $label, $now);
        });
    }

    /** @return array{Team, User, Branch} */
    private function lockContext(Team $restaurant, User $actor, int $branchId, bool $write): array
    {
        // Follow DashboardAccess's account-before-restaurant order, then lock the reviewed device.
        $actor = User::query()->sharedLock()->findOrFail($actor->id);
        if (! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException;
        }
        $restaurant = Team::query()->where('is_personal', false)->lock($write)->findOrFail($restaurant->id);

        return [$restaurant, $actor, $restaurant->branches()->findOrFail($branchId)];
    }

    /** @return array<string, mixed> */
    private function details(ServiceTerminal $device, string $branchLabel, CarbonImmutable $now): array
    {
        return ['id' => $device->id, 'name' => $device->name, 'branch' => ['id' => $device->branch_id, 'name' => $branchLabel],
            'status' => $device->status($now), 'authorized_at' => $device->authorized_at, 'expires_at' => $device->expiresAt()];
    }
}
