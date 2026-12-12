<?php

use App\Actions\Teams\CreateTeam;
use App\Exceptions\ServicePinUnavailable;
use App\Models\User;
use App\Services\ServicePinStore;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->key = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $this->key]);
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'North');
    $this->member = $this->restaurant->memberships()->sole();
    $this->pins = app(ServicePinStore::class);
});

it('checks only the selected employment even when two people choose the same PIN', function () {
    $other = app(CreateTeam::class)->handle($this->owner, 'South')->memberships()->sole();
    $coworker = $this->restaurant->memberships()->create(['user_id' => User::factory()->create()->id]);
    expect($this->pins->replace($this->member, '047293'))->toBeTrue()
        ->and($this->pins->verify($other, '047293'))->toBeFalse()
        ->and($this->pins->verify($coworker, '047293'))->toBeFalse();
    $this->pins->replace($coworker, '047293');
    $this->pins->replace($other, '834127');
    expect($this->pins->verify($this->member, '047293'))->toBeTrue()
        ->and($this->pins->verify($coworker, '047293'))->toBeTrue()
        ->and($this->pins->verify($this->member, '834127'))->toBeFalse();
    $hashes = DB::table('service_pins')->pluck('verifier');
    expect($hashes->unique())->toHaveCount(3);
    foreach ($hashes as $hash) {
        expect(password_get_info($hash)['algoName'])->toBe('argon2id')
            ->and(password_verify('047293', $hash))->toBeFalse();
    }
});

it('rotates the key on successful verification without changing the credential version', function () {
    $this->pins->replace($this->member, '047293');
    $before = DB::table('service_pins')->sole();
    $new = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $new.','.$this->key]);
    expect($this->pins->verify($this->member, '047294'))->toBeFalse()
        ->and(DB::table('service_pins')->sole())->toEqual($before)
        ->and($this->pins->verify($this->member, '047293'))->toBeTrue();
    $after = DB::table('service_pins')->sole();
    config(['auth.service_pin_keys' => $new]);
    expect($after->version)->toBe($before->version)
        ->and($after->key_id)->not->toBe($before->key_id)
        ->and($this->pins->verify($this->member, '047293'))->toBeTrue();
});

it('preserves the one previous PIN across invalidation and key rotation until replacement succeeds', function () {
    $this->pins->replace($this->member, '047293');
    expect(fn () => $this->pins->replace($this->member, '047293'))->toThrow(DomainException::class);
    DB::table('service_pins')->update(['invalidated' => true]);
    $new = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $new]);
    expect($this->pins->verify($this->member, '047293'))->toBeFalse()
        ->and(fn () => $this->pins->replace($this->member, '834127'))->toThrow(ServicePinUnavailable::class);
    config(['auth.service_pin_keys' => $new.','.$this->key]);
    expect(fn () => $this->pins->replace($this->member, '047293'))->toThrow(DomainException::class)
        ->and($this->pins->replace($this->member, '834127'))->toBeFalse();
    config(['auth.service_pin_keys' => $new]);
    expect($this->pins->verify($this->member, '834127'))->toBeTrue()
        ->and($this->pins->replace($this->member, '047293'))->toBeFalse();
    $this->assertDatabaseCount('service_pins', 1);
});

it('refuses PIN setup without a valid dedicated secret', function (string $secret) {
    config(['auth.service_pin_keys' => $secret]);
    expect(fn () => $this->pins->replace($this->member, '047293'))->toThrow(ServicePinUnavailable::class);
    $this->assertDatabaseEmpty('service_pins');
})->with(['', 'malformed', base64_encode(random_bytes(31))]);
