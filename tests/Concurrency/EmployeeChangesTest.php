<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\EmployeeReactivation;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\EmployeeInvitations;
use App\Services\EmploymentChanges;
use App\Services\RoleAdministration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    if (config('database.default') !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks.');
    }
    $this->schema = 'employee_test_'.bin2hex(random_bytes(8));
    DB::statement("CREATE SCHEMA {$this->schema}");
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->owner = User::factory()->create();
    $this->employee = User::factory()->create();
    $this->team = app(CreateTeam::class)->handle($this->owner, 'Casa Norte');
    $this->roles = app(RoleAdministration::class);
    $this->invites = app(EmployeeInvitations::class);
    $this->makeRole = function (string $name, RoleTemplate $template, PermissionScope $scope) {
        $role = new RoleDefinition($this->team->id, $name, $template, $scope);

        return $this->roles->create($this->team, $this->owner, $role, $role->revision(), (string) Str::uuid());
    };
    $this->service = ($this->makeRole)('Floor', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
    $this->admin = ($this->makeRole)('Personnel', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
});

afterEach(function () {
    if (isset($this->schema)) {
        DB::statement("DROP SCHEMA {$this->schema} CASCADE");
    }
});

// The worker must actually be waiting on this transaction before the first change is made.
function respondAfter(Team $restaurant, User $recipient, string $path, string $revision, Closure $first): string
{
    $worker = new Process([PHP_BINARY, base_path('tests/Support/respond-to-offer.php')]);
    $worker->setInput(json_encode([DB::scalar('SELECT current_schema()'), $recipient->id, $path, $revision], JSON_THROW_ON_ERROR));
    try {
        DB::transaction(function () use ($restaurant, $worker, $first) {
            Team::query()->lockForUpdate()->findOrFail($restaurant->id);
            $worker->start();
            $deadline = hrtime(true) + 8_000_000_000;
            while ($worker->isRunning() && hrtime(true) < $deadline) {
                $pid = (int) $worker->getOutput();
                if ($pid && DB::scalar('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))', [$pid])) {
                    $first();

                    return;
                }
                usleep(10000);
            }
            throw new RuntimeException('The response never waited for the restaurant lock. '.$worker->getErrorOutput());
        });
        expect($worker->wait())->toBe(0, $worker->getErrorOutput());

        return Str::after($worker->getOutput(), "\n");
    } finally {
        $worker->stop();
    }
}

it('rechecks a waiting invitation response after :dataset commits', function (string $change, string $status) {
    $actor = $this->owner;
    $coworker = User::factory()->create();
    $this->team->members()->attach($coworker);
    $this->roles->assign($this->team, $this->owner, $coworker, $this->admin);
    $other = app(CreateTeam::class)->handle($coworker, 'Casa Sur');
    $session = app(DashboardSessions::class)->authenticateWithPassword($coworker->email, 'password');
    $delegate = function (array $ids) use ($coworker) {
        $revision = $this->roles->delegationList($this->team, $this->owner, $coworker)['revision'];
        $this->roles->setDelegationList($this->team, $this->owner, $coworker, $ids, $revision);
    };
    if ($change === 'restoration') {
        $actor = $coworker;
        $delegate([$this->service->id]);
    }
    $id = $this->invites->issue($this->team, $actor, $this->employee->email, $this->service->id, (string) Str::uuid());
    $revision = $this->invites->review($this->team, $this->employee, $id)['revision'];
    $result = respondAfter($this->team, $this->employee, route('offers.respond', $id), $revision, function () use ($change, $id, $revision, $delegate, $coworker) {
        match ($change) {
            'restoration' => [$delegate([]), $delegate([$this->service->id])],
            'replacement' => $this->invites->replaceRole($this->team, $this->owner, $id, 1, $this->admin->id),
            'owner' => $this->team->update(['owner_id' => $coworker->id]),
            'expiry' => DB::table('employee_invitations')->where('id', $id)->update(['expires_at' => DB::raw('clock_timestamp()')]),
            'acceptance', 'decline' => $this->invites->respond($this->team, $this->employee, $id, $revision, $change === 'acceptance'),
        };
    });
    expect($result)->toBe($change === 'replacement' ? 'review' : 'redirect');
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => $status]);
    $accepted = $status === 'accepted';
    expect($this->employee->teamMemberships()->count())->toBe($accepted ? 1 : 0)
        ->and(DB::table('employee_invitation_notices')->where('event', 'accepted')->count())->toBe($accepted ? 1 : 0);
    $this->assertDatabaseCount('role_assignments', $accepted ? 2 : 1);
    $this->assertDatabaseCount('role_delegations', $change === 'restoration' ? 1 : 0);
    expect(app(DashboardSessions::class)->withAccess($other, $session, false, fn (User $user) => $user->id))->toBe($coworker->id);
})->with([
    'loss and restoration of delegation' => ['restoration', 'cancelled'],
    'role replacement' => ['replacement', 'pending'],
    'ownership change' => ['owner', 'cancelled'],
    'deadline' => ['expiry', 'expired'],
    'another acceptance' => ['acceptance', 'accepted'],
    'a decline' => ['decline', 'declined'],
]);

it('does not restore inactive employment when :dataset wins the lock before acceptance', function (string $event) {
    $member = $this->team->memberships()->create(['user_id' => $this->employee->id, 'status' => EmploymentStatus::Inactive]);
    $manage = route('reactivation.edit', [$this->team, $member->id]);
    $page = $this->dashboardAs($this->owner, $this->team)->get($manage)->assertOk();
    $this->post($manage, ['action' => 'send', 'roles' => [$this->service->id], 'attempt' => $page->inertiaProps('attempt'),
        'revision' => $page->inertiaProps('revision')])->assertSessionHasNoErrors();
    $url = route('reactivation-response.show', EmployeeReactivation::sole()->id);
    $revision = $this->actingAs($this->employee)->get($url)->inertiaProps('revision');
    $result = respondAfter($this->team, $this->employee, $url, $revision, function () use ($member, $event) {
        app(EmploymentChanges::class)->record($this->team, $member, $event, (string) Str::uuid(), Str::random(64));
    });
    expect($result)->toBe('redirect')->and($member->fresh()->status)->toBe(EmploymentStatus::Terminated)
        ->and(EmployeeReactivation::sole()->status)->toBe('cancelled');
    $this->assertDatabaseCount('employment_changes', 1);
    $this->assertDatabaseCount('departure_owner_notices', $event === 'departed' ? 1 : 0);
    $this->assertDatabaseMissing('reactivation_notices', ['event' => 'accepted']);
    $this->assertDatabaseEmpty('role_assignments');
})->with(['termination' => ['terminated'], 'voluntary departure' => ['departed']]);
