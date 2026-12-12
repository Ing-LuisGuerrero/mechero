<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Enums\TeamRole;
use App\Models\DashboardSession;
use App\Models\RoleSnapshot;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\EmployeeAccessDirectory;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->sessions = app(DashboardSessions::class);
    $this->owner = User::factory()->make();
    $this->owner->save();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Mechero');
    $this->useDashboard = fn (string $credential) => $this->sessions->withAccess(
        $this->restaurant, $credential, false,
        fn (User $actor, Team $restaurant) => [$actor->id, $restaurant->id],
    );
});

it('rejects credentials from the other area and renews or ends only the chosen area', function () {
    $service = app(PersonalServiceSessions::class);
    $dashboard = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $personal = $service->authenticateWithPassword($this->owner->email, 'password');
    expect(fn () => $service->authenticatedUser($dashboard))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->sessions->authenticatedUser($personal))->toThrow(AuthorizationException::class);
    $this->time = $this->time->addMinutes(20);
    expect($service->recordActivity($personal))->toBe(1800000)
        ->and($this->sessions->remainingMilliseconds($dashboard))->toBe(600000);
    $this->sessions->end($dashboard);
    $this->actingAs(User::factory()->create());
    expect($service->authenticatedUser($personal)->id)->toBe($this->owner->id);
    $this->time = $this->time->addMinutes(30);
    expect(fn () => $service->recordActivity($personal))->toThrow(AuthorizationException::class);
});

it('requires configured MFA for personal Service and honors account-wide revocation', function () {
    $service = app(PersonalServiceSessions::class);
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['once']))])->save();
    expect(fn () => $service->authenticateWithPassword($this->owner->email, 'password'))->toThrow(AuthorizationException::class);
    $personal = $service->authenticateWithPassword($this->owner->email, 'password', recoveryCode: 'once');
    expect(fn () => $this->sessions->authenticateWithPassword($this->owner->email, 'password', recoveryCode: 'once'))->toThrow(AuthorizationException::class);
    $this->sessions->endAllFor($this->owner);
    expect(fn () => $service->authenticatedUser($personal))->toThrow(AuthorizationException::class);
});

it('issues independent Dashboard credentials without logging into the account guard or storing the secrets', function () {
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $another = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $session = DashboardSession::query()->where('credential_hash', hash('sha256', $credential))->sole();

    expect($credential)->toHaveLength(64)->not->toBe($another)
        ->and($session->authenticated_at->toIso8601String())->toBe('2026-12-11T10:00:00+00:00')
        ->and($session->idle_expires_at->toIso8601String())->toBe('2026-12-11T10:30:00+00:00')
        ->and($session->absolute_expires_at->toIso8601String())->toBe('2026-12-11T22:00:00+00:00')
        ->and(json_encode(DB::table('dashboard_sessions')->get()))->not->toContain($credential)
        ->and($session->toArray())->not->toHaveKeys(['credential_hash', 'security_version'])
        ->and(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);
    $this->assertGuest('web');
});

it('requires fresh verified-account credentials even when the account guard is authenticated', function (string $failure) {
    $this->actingAs($this->owner);
    if ($failure === 'unverified account') {
        $this->owner->forceFill(['email_verified_at' => null])->save();
    }
    $email = $failure === 'unknown account' ? 'absent@example.test' : $this->owner->email;
    $password = $failure === 'wrong password' ? 'incorrect' : 'password';

    expect(fn () => $this->sessions->authenticateWithPassword($email, $password))->toThrow(AuthorizationException::class);
    expect(fn () => ($this->useDashboard)('account-cookie-or-remember-token'))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dashboard_sessions', 0);
})->with(['unknown account', 'wrong password', 'unverified account']);

it('requires configured MFA and accepts a real TOTP in the same fresh password ceremony', function () {
    $this->owner->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    foreach ([null, 'not-a-valid-code'] as $code) {
        expect(fn () => $this->sessions->authenticateWithPassword($this->owner->email, 'password', $code))
            ->toThrow(AuthorizationException::class);
    }
    $this->assertDatabaseCount('dashboard_sessions', 0);
    $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password', $code);

    expect(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);
    $this->assertGuest('web');
});

it('consumes an existing recovery code once without ending another session', function () {
    $other = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $this->owner->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['existing-recovery-code'])),
    ])->save();
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password', recoveryCode: 'existing-recovery-code');

    expect(fn () => $this->sessions->authenticateWithPassword($this->owner->email, 'password', recoveryCode: 'existing-recovery-code'))
        ->toThrow(AuthorizationException::class);
    expect($this->owner->fresh()->recoveryCodes())->not->toContain('existing-recovery-code')
        ->and(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id])
        ->and(($this->useDashboard)($other))->toBe([$this->owner->id, $this->restaurant->id]);
    $this->assertDatabaseCount('dashboard_sessions', 2);
});

it('denies protected work and late activity at the exact idle deadline', function (int $seconds, bool $allowed) {
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $this->time = $this->time->addSeconds($seconds);
    if ($allowed) {
        expect(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);
    } else {
        expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
        expect(fn () => $this->sessions->recordActivity($credential))->toThrow(AuthorizationException::class);
    }
    expect(DashboardSession::query()->sole()->idle_expires_at->toIso8601String())->toBe('2026-12-11T10:30:00+00:00');
})->with([[1799, true], [1800, false], [1801, false]]);

it('preserves subsecond deadlines instead of expiring a session before thirty full minutes', function () {
    $this->time = $this->time->addMicroseconds(250000);
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $this->time = $this->time->addMinutes(30)->subMicrosecond();
    expect(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);

    $this->time = $this->time->addMicrosecond();
    expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
});

it('extends only the active Dashboard credential and never counts protected reads as activity', function () {
    $active = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $other = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $this->time = $this->time->addMinutes(19);
    $this->sessions->recordActivity($active);
    $this->time = $this->time->addMinutes(12);

    expect(($this->useDashboard)($active))->toBe([$this->owner->id, $this->restaurant->id]);
    expect(fn () => ($this->useDashboard)($other))->toThrow(AuthorizationException::class);
    $session = DashboardSession::query()->where('credential_hash', hash('sha256', $active))->sole();
    expect($session->idle_expires_at->toIso8601String())->toBe('2026-12-11T10:49:00+00:00')
        ->and($session->absolute_expires_at->toIso8601String())->toBe('2026-12-11T22:00:00+00:00');
});

it('ends Dashboard at twelve hours despite continued activity', function (int $seconds, bool $allowed) {
    $start = $this->time;
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    for ($minutes = 29; $minutes < 720; $minutes += 29) {
        $this->time = $start->addMinutes($minutes);
        $this->sessions->recordActivity($credential);
    }
    $this->time = $start->addSeconds($seconds);
    if ($allowed) {
        expect(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);
    } else {
        expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
        expect(fn () => $this->sessions->recordActivity($credential))->toThrow(AuthorizationException::class);
    }
    expect(DashboardSession::query()->sole()->idle_expires_at->toIso8601String())->toBe('2026-12-11T22:00:00+00:00');
})->with([[43199, true], [43200, false], [43201, false]]);

it('ends only the selected browser credential and never revives it with late activity or a new login', function () {
    $laptop = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $phone = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $this->sessions->end($laptop);
    $this->sessions->end($laptop);
    $fresh = $this->sessions->authenticateWithPassword($this->owner->email, 'password');

    expect(fn () => ($this->useDashboard)($laptop))->toThrow(AuthorizationException::class);
    expect(fn () => $this->sessions->recordActivity($laptop))->toThrow(AuthorizationException::class);
    expect(($this->useDashboard)($phone))->toBe([$this->owner->id, $this->restaurant->id])
        ->and(($this->useDashboard)($fresh))->toBe([$this->owner->id, $this->restaurant->id]);
});

it('invalidates every old employee-session version while preserving a coworker and fresh authentication', function () {
    $laptop = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $phone = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $coworker = User::factory()->make();
    $coworker->save();
    $otherRestaurant = app(CreateTeam::class)->handle($coworker, 'Other');
    $other = $this->sessions->authenticateWithPassword($coworker->email, 'password');
    $this->sessions->endAllFor($this->owner);
    foreach ([$laptop, $phone] as $credential) {
        expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
        expect(fn () => $this->sessions->recordActivity($credential))->toThrow(AuthorizationException::class);
    }
    $fresh = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    expect(($this->useDashboard)($fresh))->toBe([$this->owner->id, $this->restaurant->id])
        ->and($this->sessions->withAccess($otherRestaurant, $other, false, fn (User $actor) => $actor->id))->toBe($coworker->id);
});

it('uses the explicit restaurant and credential actor instead of the account guard or preferred restaurant', function () {
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $other = User::factory()->create();
    $this->actingAs($other);
    $this->owner->forceFill(['current_team_id' => $other->current_team_id])->save();

    expect(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);
    expect(fn () => $this->sessions->withAccess($other->currentTeam, $credential, false, fn () => 'unauthorized'))
        ->toThrow(AuthorizationException::class);
});

it('requires current active employment despite an already issued credential', function (string $status) {
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => $status]);

    expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
})->with(['inactive', 'terminated']);

it('rolls back protected writes when their operation rejects the action', function () {
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    expect(fn () => $this->sessions->withAccess($this->restaurant, $credential, true, function () {
        $this->restaurant->categories()->create(['name' => 'Rejected category']);
        throw new DomainException('The reviewed action is no longer valid.');
    }))->toThrow(DomainException::class);
    $this->assertDatabaseMissing('categories', ['name' => 'Rejected category']);
});

it('rolls back work that reaches its session deadline while waiting on an operation', function () {
    $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
    expect(fn () => $this->sessions->withAccess($this->restaurant, $credential, true, function () {
        $this->restaurant->categories()->create(['name' => 'Expired category']);
        $this->time = $this->time->addMinutes(30);
    }))->toThrow(AuthorizationException::class);
    $this->assertDatabaseMissing('categories', ['name' => 'Expired category']);
});

it('reads database time instead of the application test clock', function () {
    $before = microtime(true);
    $time = (new DatabaseClock)->now();
    $after = microtime(true);
    expect($time->getTimestamp())->toBeGreaterThanOrEqual((int) $before - 1)->toBeLessThanOrEqual((int) $after + 1);
});

describe('restaurant entry revocation', function () {
    beforeEach(function () {
        $this->employee = User::factory()->make();
        $this->employee->save();
        $this->restaurant->memberships()->create(['user_id' => $this->employee->id, 'role' => TeamRole::Member]);
        $this->roles = app(RoleAdministration::class);
        $this->createRole = function (RoleTemplate $template): RoleSnapshot {
            $scope = $template === RoleTemplate::EmployeeAdministrator ? PermissionScope::Restaurant : PermissionScope::AllBranches;
            $definition = new RoleDefinition($this->restaurant->id, $template->label(), $template, $scope);

            return $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        };
        $this->terminalRole = ($this->createRole)(RoleTemplate::TerminalAdministrator);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
    });

    it('requires fresh authentication after the final Dashboard grant is removed and restored', function () {
        $credential = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);

        expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
        $fresh = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        expect(($this->useDashboard)($fresh))->toBe([$this->employee->id, $this->restaurant->id]);
    });

    it('preserves another restaurant while ending the affected restaurant across devices', function () {
        $otherRestaurant = app(CreateTeam::class)->handle($this->employee, 'Independent restaurant');
        $laptop = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        $phone = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        foreach ([$laptop, $phone] as $credential) {
            expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
            expect($this->sessions->withAccess($otherRestaurant, $credential, false, fn (User $actor) => $actor->id))->toBe($this->employee->id);
        }
    });

    it('preserves Dashboard entry through overlapping grants while immediately denying a removed action', function () {
        $personnel = ($this->createRole)(RoleTemplate::EmployeeAdministrator);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $personnel);
        $credential = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        $directory = fn () => $this->sessions->withAccess($this->restaurant, $credential, false,
            fn (User $actor, Team $restaurant) => app(EmployeeAccessDirectory::class)->employees($restaurant, $actor));
        expect($directory())->toHaveCount(2);

        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $personnel);
        expect(($this->useDashboard)($credential))->toBe([$this->employee->id, $this->restaurant->id]);
        expect($directory)->toThrow(AuthorizationException::class);
    });

    it('does not treat a repeated removal or a later grant as another entry loss', function () {
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $fresh = $this->sessions->authenticateWithPassword($this->employee->email, 'password');
        $this->roles->remove($this->restaurant, $this->owner, $this->employee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $this->employee, $this->terminalRole);

        expect(($this->useDashboard)($fresh))->toBe([$this->employee->id, $this->restaurant->id]);
    });

    it('checks current grants for employment created after authentication without reviving a later entry loss', function () {
        $newEmployee = User::factory()->make();
        $newEmployee->save();
        $credential = $this->sessions->authenticateWithPassword($newEmployee->email, 'password');
        $this->restaurant->memberships()->create(['user_id' => $newEmployee->id, 'role' => TeamRole::Member]);
        $this->roles->assign($this->restaurant, $this->owner, $newEmployee, $this->terminalRole);
        expect(($this->useDashboard)($credential))->toBe([$newEmployee->id, $this->restaurant->id]);

        $this->roles->remove($this->restaurant, $this->owner, $newEmployee, $this->terminalRole);
        $this->roles->assign($this->restaurant, $this->owner, $newEmployee, $this->terminalRole);
        expect(fn () => ($this->useDashboard)($credential))->toThrow(AuthorizationException::class);
    });

    it('does not end the owner session when an ordinary entry-granting role is removed', function () {
        $this->roles->assign($this->restaurant, $this->owner, $this->owner, $this->terminalRole);
        $credential = $this->sessions->authenticateWithPassword($this->owner->email, 'password');
        $this->roles->remove($this->restaurant, $this->owner, $this->owner, $this->terminalRole);

        expect(($this->useDashboard)($credential))->toBe([$this->owner->id, $this->restaurant->id]);
    });
});
