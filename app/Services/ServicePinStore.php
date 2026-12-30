<?php

namespace App\Services;

use App\Exceptions\ServicePinUnavailable;
use App\Models\Membership;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;
use stdClass;

/** Credential storage only. The caller authorizes the operation and locks the employment. */
final class ServicePinStore
{
    /** Returns true for first setup, false for replacement. */
    public function replace(Membership $employment, #[SensitiveParameter] string $pin): bool
    {
        $stored = DB::table('service_pins')->where('membership_id', $employment->id)->lockForUpdate()->first();
        $keys = $this->keys();
        if ($stored && $this->matches($employment, $pin, $stored, $keys)) {
            throw new DomainException('Choose a different Service PIN.');
        }

        DB::table('service_pins')->updateOrInsert(['membership_id' => $employment->id], [
            'verifier' => Hash::driver('argon2id')->make($this->input($employment, $pin, reset($keys))),
            'key_id' => array_key_first($keys),
            'version' => (string) Str::uuid(),
            'invalidated' => false,
        ]);

        return $stored === null;
    }

    /**
     * @param  array<int, int>  $members
     * @return array<int, string>
     */
    public function availableVersions(array $members): array
    {
        return DB::table('service_pins')->whereIn('membership_id', $members)->where('invalidated', false)
            ->whereIn('key_id', array_keys($this->keys()))->pluck('version', 'membership_id')->all();
    }

    public function currentVersion(Membership $employment): ?string
    {
        return DB::table('service_pins')->where('membership_id', $employment->id)->where('invalidated', false)
            ->sharedLock()->value('version');
    }

    public function verify(Membership $employment, #[SensitiveParameter] string $pin): bool
    {
        $record = DB::table('service_pins')->where('membership_id', $employment->id);
        $stored = $record->lockForUpdate()->first();
        if (! $stored || $stored->invalidated) {
            return false;
        }

        $keys = $this->keys();
        if (! $this->matches($employment, $pin, $stored, $keys)) {
            return false;
        }

        $hasher = Hash::driver('argon2id');
        if ($stored->key_id !== array_key_first($keys) || $hasher->needsRehash($stored->verifier)) {
            $record->where('version', $stored->version)->update([
                'verifier' => $hasher->make($this->input($employment, $pin, reset($keys))),
                'key_id' => array_key_first($keys),
            ]);
        }

        return true;
    }

    /** @param non-empty-array<string, string> $keys */
    private function matches(Membership $employment, #[SensitiveParameter] string $pin, stdClass $stored, #[SensitiveParameter] array $keys): bool
    {
        $key = $keys[$stored->key_id] ?? throw new ServicePinUnavailable('The required Service PIN key is unavailable.');
        $hasher = Hash::driver('argon2id');
        if ($hasher->info($stored->verifier)['algoName'] !== 'argon2id') {
            throw new ServicePinUnavailable('The stored Service PIN verifier is invalid.');
        }

        return $hasher->check($this->input($employment, $pin, $key), $stored->verifier);
    }

    private function input(Membership $employment, #[SensitiveParameter] string $pin, #[SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', "service-pin:{$employment->team_id}:{$employment->id}:{$pin}", $key);
    }

    /** @return non-empty-array<string, string> */
    private function keys(): array
    {
        $keys = [];
        foreach (explode(',', config('auth.service_pin_keys')) as $encoded) {
            $key = base64_decode($encoded, true);
            if ($key === false || strlen($key) !== 32) {
                throw new ServicePinUnavailable('Service PIN keys are not configured correctly.');
            }
            $keys[hash('sha256', $key)] = $key;
        }

        return $keys;
    }
}
