<?php

namespace App\Services;

use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use stdClass;

final class TerminalPairing
{
    public function __construct(private DatabaseClock $clock, private EffectivePermissions $permissions, private AccountSecondFactor $factor) {}

    /** @return array{code: string, proof: string}|null Only the winning start sets a provisional cookie. */
    public function start(string $browser): ?array
    {
        return DB::transaction(function () use ($browser) {
            $now = $this->clock->now();
            DB::table('terminal_pairings')->where('browser_hash', $browser)->where('expires_at', '<=', $now->format('Y-m-d H:i:s.u'))->delete();
            $code = strtoupper(bin2hex(random_bytes(6)));
            $proof = bin2hex(random_bytes(32));
            // Concurrent starts share the first request and never reset its clock.
            $created = DB::table('terminal_pairings')->insertOrIgnore([
                'browser_hash' => $browser, 'code' => $code, 'provisional_hash' => hash('sha256', $proof),
                'source_generation' => ServiceTerminal::where('browser_hash', $browser)->value('generation'),
                'identifier' => (string) random_int(100000, 999999),
                'expires_at' => $now->addMinutes(5)->format('Y-m-d H:i:s.u'),
            ]);

            return $created ? compact('code', 'proof') : null;
        });
    }

    public function cancel(string $browser, string $code): void
    {
        DB::table('terminal_pairings')->where('browser_hash', $browser)->where('code', $code)->delete();
    }

    /** @return array<string, mixed>|null */
    public function pending(string $browser): ?array
    {
        $pair = DB::table('terminal_pairings')->where('browser_hash', $browser)->first();
        if (! $pair || ! $this->live($pair)) {
            return null;
        }
        $branch = $pair->branch_id ? Branch::find((int) $pair->branch_id) : null;

        return ['code' => $pair->code, 'identifier' => $pair->identifier, 'expires' => CarbonImmutable::parse($pair->expires_at, 'UTC'),
            'review' => $branch ? ['name' => $pair->name, 'restaurant' => Team::findOrFail($branch->restaurant_id)->name,
                'branch' => $branch->label(), 'revision' => $pair->revision] : null];
    }

    /**
     * EnsureDashboardAccess holds the account and restaurant through this operation.
     *
     * @param  array<string, string|null>  $confirmation
     * @return array<string, mixed>
     */
    public function review(Team $restaurant, User $actor, int $branchId, string $code, string $name, #[SensitiveParameter] array $confirmation): array
    {
        $branch = $restaurant->branches()->whereNull('closed_at')->sharedLock()->findOrFail($branchId);
        $this->authorize($restaurant, $actor, $branch);
        $pair = DB::table('terminal_pairings')->where('code', $code)->lockForUpdate()->first();
        abort_unless($pair && $this->live($pair) && ! $pair->revision, 409);
        $this->source($pair, $branch);
        $browser = hash('sha256', session()->getId());
        $revision = $this->revision($restaurant, $actor, $browser, $branch, $pair, $name);
        if (! $confirmation) {
            return ['revision' => $revision, 'requires_mfa' => $actor->hasEnabledTwoFactorAuthentication(),
                'name' => $name, 'restaurant' => $restaurant->name, 'branch' => $branch->label(), 'code' => $code];
        }
        abort_unless(hash_equals($revision, (string) $confirmation['revision']) && hash_equals($pair->identifier, (string) $confirmation['identifier']), 409);
        $key = 'terminal-confirmation:'.$actor->id;
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429);
        try {
            if (! Hash::check((string) $confirmation['password'], $actor->password)) {
                throw new AuthorizationException;
            }
            $this->factor->verify($actor, $confirmation['factor'] ?? null, $confirmation['recovery_code'] ?? null);
        } catch (AuthorizationException) {
            RateLimiter::hit($key);
            abort(422, 'Check your account credentials.');
        }
        $until = $this->clock->now()->addMinutes(5);
        DB::table('terminal_pairings')->where('code', $code)->update([
            'branch_id' => $branch->id, 'approved_by' => $actor->id, 'approval_browser_hash' => $browser, 'name' => $name,
            'revision' => $revision, 'confirmed_until' => $until->format('Y-m-d H:i:s.u'),
        ]);
        abort_unless($this->live($pair), 409);

        return ['confirmed' => true];
    }

    /** Only a confirmed target can promote its previously delivered proof. */
    public function complete(string $browser, string $code, string $revision, #[SensitiveParameter] string $proof): void
    {
        DB::transaction(function () use ($browser, $code, $revision, $proof) {
            // Locate the locks without trusting the unlocked lookup. Follow Dashboard lock order.
            $query = DB::table('terminal_pairings')->where('browser_hash', $browser)->where('code', $code)->where('revision', $revision);
            $hint = (clone $query)->first();
            abort_unless($hint && $this->live($hint) && hash_equals($hint->provisional_hash, hash('sha256', $proof)), 409);
            $branchId = (int) $hint->branch_id;
            $actor = User::query()->sharedLock()->findOrFail((int) $hint->approved_by);
            $restaurant = Team::query()->where('is_personal', false)->lockForUpdate()->findOrFail(Branch::findOrFail($branchId)->restaurant_id);
            abort_unless($actor->hasVerifiedEmail() && $this->permissions->has($restaurant, $actor, AccessPermission::AccessDashboard), 403);
            $branch = $restaurant->branches()->whereNull('closed_at')->sharedLock()->findOrFail($branchId);
            $this->authorize($restaurant, $actor, $branch);
            $pair = (clone $query)->lockForUpdate()->first();
            abort_unless($pair && $this->live($pair) && hash_equals($revision, $this->revision($restaurant, $actor, $pair->approval_browser_hash, $branch, $pair, $pair->name)), 409);
            $device = $this->source($pair, $branch) ?? new ServiceTerminal;
            $device->forceFill(['browser_hash' => $browser, 'generation' => $code, 'credential_hash' => $pair->provisional_hash,
                'branch_id' => $branch->id, 'name' => $pair->name, 'authorized_at' => $this->clock->now()])->save();
            DB::table('terminal_employee_sessions')->where('terminal_id', $device->id)->delete();
            $query->delete();
            abort_unless($this->live($pair), 409);
        });
    }

    private function source(stdClass $pair, Branch $branch): ?ServiceTerminal
    {
        $device = ServiceTerminal::where('browser_hash', $pair->browser_hash)->lockForUpdate()->first();
        abort_unless($device?->generation === $pair->source_generation && (! $device || $device->branch_id === $branch->id), 409);

        return $device;
    }

    private function authorize(Team $restaurant, User $actor, Branch $branch): void
    {
        abort_unless(! $restaurant->withdrawn_at && $this->permissions->has($restaurant, $actor, AccessPermission::AuthorizeTerminals, $branch), 403);
    }

    private function live(stdClass $pair): bool
    {
        $now = $this->clock->now();

        return $now->lt(CarbonImmutable::parse($pair->expires_at, 'UTC'))
            && (! $pair->confirmed_until || $now->lt(CarbonImmutable::parse($pair->confirmed_until, 'UTC')));
    }

    private function revision(Team $restaurant, User $actor, string $browser, Branch $branch, stdClass $pair, string $name): string
    {
        $employment = $this->permissions->activeEmployment($restaurant, $actor);

        return hash_hmac('sha256', json_encode(['authorize-terminal', $actor->id, $actor->loginFingerprint(), $browser, $employment?->id, $employment?->dashboard_entry_version,
            $restaurant->id, $restaurant->name, $restaurant->reactivation_version,
            $branch->id, $branch->name, $branch->label(), $branch->closure_version, $name, $pair->browser_hash,
            $pair->code, $pair->identifier, $pair->expires_at, $pair->source_generation, $pair->provisional_hash], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
