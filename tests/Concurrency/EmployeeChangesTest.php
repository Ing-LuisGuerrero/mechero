<?php

use App\Actions\Fortify\ChangeAccountPassword;
use App\Actions\Teams\CreateTeam;
use App\Data\ApprovalInput;
use App\Data\OrderInput;
use App\Data\RoleDefinition;
use App\Data\Seating;
use App\Enums\ApprovalAction;
use App\Enums\BillCancellationReason;
use App\Enums\EmploymentAction;
use App\Enums\EmploymentStatus;
use App\Enums\OrderAction;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\EmployeeReactivation;
use App\Models\Membership;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAccess;
use App\Services\DatabaseClock;
use App\Services\EmployeeInvitations;
use App\Services\EmploymentChanges;
use App\Services\RoleAdministration;
use App\Services\ServicePinStore;
use App\Services\TerminalAdministration;
use App\Services\TerminalPairing;
use App\Services\TerminalSessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\Support\SharedDatabaseClock;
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

    return afterLockedChange($restaurant, $worker, $first);
}

function afterLockedChange(Team|Membership|Closure $record, Process $worker, Closure $first, ?string $waitingOn = null): string
{
    try {
        DB::transaction(function () use ($record, $worker, $first, $waitingOn) {
            if ($record instanceof Closure) {
                $record();
            } else {
                $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            }
            $worker->start();
            $deadline = hrtime(true) + 8_000_000_000;
            while ($worker->isRunning() && hrtime(true) < $deadline) {
                $pid = (int) $worker->getOutput();
                if ($pid && DB::scalar('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))', [$pid])) {
                    if ($waitingOn !== null) {
                        expect(DB::scalar('SELECT query FROM pg_stat_activity WHERE pid = ?', [$pid]))->toContain($waitingOn);
                    }
                    $first();

                    return;
                }
                usleep(10000);
            }
            throw new RuntimeException('The response never waited for the row lock. '.$worker->getErrorOutput());
        });
        expect($worker->wait())->toBe(0, $worker->getErrorOutput());

        return Str::after($worker->getOutput(), "\n");
    } finally {
        $worker->stop();
    }
}

describe('guest approvals', function () {
    beforeEach(function () {
        $key = base64_encode(random_bytes(32));
        config(['auth.service_pin_keys' => $key]);
        $branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
        $branch->forceFill(['table_service' => true])->save();
        $table = $branch->tables()->create(['name' => 'Window']);
        $table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
        $pins = app(ServicePinStore::class);
        $this->approver = $this->team->memberships()->sole();
        $pins->replace($this->approver, '047293');
        $this->waiter = $this->team->memberships()->create(['user_id' => $this->employee->id]);
        $pins->replace($this->waiter, '731905');
        $all = ['scope' => 'all_branches', 'branches' => []];
        $definition = new RoleDefinition($this->team->id, 'Waiter', RoleTemplate::CustomService, [
            'service:access' => $all, 'floor:view' => $all, 'bills:open' => $all, 'bills:update-guests' => ['level' => 'requires_approval'] + $all,
        ]);
        $role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $this->roles->assign($this->team, $this->owner, $this->employee, $role);
        $this->sessions = app(TerminalSessions::class);
        $propose = function (string $proof, int $guests) use ($branch, $table) {
            ServiceTerminal::forceCreate(['name' => $proof, 'branch_id' => $branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', $proof)]);
            $selection = array_column($this->sessions->screen($this->team, $proof)['names'], 'selection', 'name')[$this->employee->name];
            expect($this->sessions->unlock($this->team, $proof, $selection, '731905'))->toBeTrue();
            $screen = $this->sessions->screen($this->team, $proof)['actor']['screen'];
            if ($proof === 'first') {
                $this->sessions->screen($this->team, $proof, $screen, new Seating($table->id, 2, seatingVersion: 0));
            }
            $edit = new Seating($table->id, $guests, DB::table('bills')->sole()->id, 2);

            return [$screen, $this->sessions->screen($this->team, $proof, $screen, $edit)['actor']['approval']];
        };
        [$this->screen, $this->review] = $propose('first', 4);
        $this->confirmation = function (string $proof, string $pin = '047293') use ($key, $propose) {
            [$screen, $review] = $proof === 'first' ? [$this->screen, $this->review] : $propose($proof, 5);
            $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);

            return $worker->setInput(json_encode([$this->schema, 'approve', [$this->team->id, $proof, $screen, $pin, $key, $review]], JSON_THROW_ON_ERROR));
        };
    });

    it('requires a new selection without charging the PIN when the approver changes name during the wait', function (string $pin) {
        $result = afterLockedChange($this->approver, ($this->confirmation)('first', $pin), fn () => $this->owner->update(['name' => 'Sonia Reyes']));

        expect(DB::table('bills')->sole()->guest_count)->toBe(2)->and($result)->toBe('denied');
        $this->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_pin_retries');
        $review = $this->sessions->screen($this->team, 'first')['actor']['approval'];
        expect($review['id'])->toBe($this->review['id'])->and($review['candidates'][0]['name'])->toBe('Sonia Reyes');
        $confirm = new ApprovalInput($review['id'], ApprovalAction::Confirm, $review['candidates'][0]['selection'], '047293');
        expect($this->sessions->screen($this->team, 'first', $this->screen, $confirm)['actor']['result'])->toBe('updated');
        $this->assertDatabaseCount('guest_count_changes', 1);
    })->with(['correct PIN' => '047293', 'wrong PIN' => '731905']);

    it('rejects a waiting approval when :dataset', function (bool $changePassword) {
        $result = afterLockedChange(function () {
            // Hold the account and the later PIN check so an unlocked account read cannot win the race.
            User::query()->lockForUpdate()->findOrFail($this->employee->id);
            Membership::query()->lockForUpdate()->findOrFail($this->approver->id);
        }, ($this->confirmation)('first'), function () use ($changePassword) {
            if ($changePassword) {
                app(ChangeAccountPassword::class)->handle($this->employee, 'password', 'replacement-password');
            } else {
                // Expire the session after the worker started, before it can renew the idle deadline.
                DB::table('terminal_employee_sessions')->update(['idle_expires_at' => DB::raw('clock_timestamp()')]);
            }
        });

        expect(DB::table('bills')->sole()->guest_count)->toBe(2)->and($result)->toBe('locked');
        $this->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_approvals')->assertDatabaseEmpty('terminal_employee_sessions');
    })->with(['the waiter changes their password first' => true, 'the terminal session expires first' => false]);

    it('records one guest change when an approval races a :dataset', function (string $other) {
        $result = afterLockedChange(function () {
            $confirm = new ApprovalInput($this->review['id'], ApprovalAction::Confirm, $this->review['candidates'][0]['selection'], '047293');
            expect($this->sessions->screen($this->team, 'first', $this->screen, $confirm)['actor']['result'])->toBe('updated');
        }, ($this->confirmation)($other), fn () => $this->assertDatabaseCount('guest_count_changes', 1));
        expect($result)->toBe('stale')->and(DB::table('bills')->sole()->guest_count)->toBe(4);
        $change = DB::table('guest_count_changes')->sole();
        expect((array) DB::table('service_approvals')->sole())->toMatchArray([
            'requested_by' => $this->waiter->id, 'approved_by' => $this->approver->id, 'guest_count_change_id' => $change->id,
        ]);
    })->with(['duplicate confirmation' => 'first', 'competing terminal edit' => 'second']);
});

function openOrderOnTwoTerminals(Team $team): array
{
    $key = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $key]);
    $team->forceFill(['currency' => 'MXN'])->save();
    $product = $team->products()->create(['name' => 'Burger', 'category_id' => $team->categories()->create(['name' => 'Food'])->id, 'price' => '120', 'currency' => 'MXN']);
    $product->publish($product->draftRevision());
    $branch = $team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $branch->forceFill(['table_service' => true])->save();
    $table = $branch->tables()->create(['name' => '5']);
    $table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
    $sessions = app(TerminalSessions::class);
    app(ServicePinStore::class)->replace($team->memberships()->sole(), '047293');
    foreach (['first', 'second'] as $proof) {
        ServiceTerminal::forceCreate(['name' => $proof, 'branch_id' => $branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', $proof)]);
        $selection = $sessions->screen($team, $proof)['names'][0]['selection'];
        expect($sessions->unlock($team, $proof, $selection, '047293'))->toBeTrue();
        $screens[$proof] = $sessions->screen($team, $proof)['actor']['screen'];
    }
    $bill = $sessions->screen($team, 'first', $screens['first'], new Seating($table->id, 2, seatingVersion: 0))['actor']['tables'][0]['orderBill'];

    return [$sessions, $screens, $bill, $product, $key, $table];
}

it('rejects an opening from the previous availability even if cancellation commits while it waits', function () {
    [$sessions, $screens, $bill, , $key, $table] = openOrderOnTwoTerminals($this->team);
    $submit = fn (OrderInput $order) => $sessions->screen($this->team, 'first', $screens['first'], order: $order)['actor']['orders'];
    $review = $submit(new OrderInput($bill, OrderAction::View))['cancellationReview'];
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'seat', [$this->team->id, 'second', $screens['second'], $table->id, $key]], JSON_THROW_ON_ERROR));
    $result = afterLockedChange($this->team, $worker, function () use ($submit, $bill, $review) {
        $cancel = new OrderInput($bill, OrderAction::Cancel, review: $review, reason: BillCancellationReason::OpenedByMistake);
        expect($submit($cancel)['cancelled'])->toBeTrue();
    });

    expect($result)->toBe('available');
    $this->assertDatabaseCount('bills', 1)->assertDatabaseHas('bill_cancellations', ['bill_id' => $bill]);
});

it('preserves the draft when :dataset during a waiting cancellation', function (bool $password) {
    if (! $password) {
        DB::statement('CREATE TABLE test_clock AS SELECT clock_timestamp() AS instant');
        $this->app->instance(DatabaseClock::class, new SharedDatabaseClock);
    }
    [$sessions, $screens, $bill, $product, $key] = openOrderOnTwoTerminals($this->team);
    $add = new OrderInput($bill, OrderAction::Add, product: $product->id, quantity: 2, operation: (string) Str::uuid());
    $review = $sessions->screen($this->team, 'first', $screens['first'], order: $add)['actor']['orders']['cancellationReview'];
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, $password ? 'cancel' : 'expiring-cancel', [$this->team->id, 'second', $screens['second'], $bill, $key, $review]], JSON_THROW_ON_ERROR));
    if (! $password) {
        $terminal = ServiceTerminal::where('screen_version', $screens['second'])->sole();
        DB::table('terminal_employee_sessions')->where('terminal_id', $terminal->id)
            ->update(['absolute_expires_at' => DB::raw("(SELECT instant FROM test_clock) + interval '2 seconds'")]);
    }

    $result = afterLockedChange(function () use ($password, $bill) {
        if ($password) {
            User::query()->lockForUpdate()->findOrFail($this->owner->id);
        }
        DB::table('bills')->where('id', $bill)->lockForUpdate()->sole();
    }, $worker, function () use ($password) {
        if ($password) {
            app(ChangeAccountPassword::class)->handle($this->owner, 'password', Str::random(28));
        } else {
            DB::statement("UPDATE test_clock SET instant = instant + interval '2 seconds'");
        }
    });

    expect($result)->toBe($password ? 'locked' : 'denied')
        ->and($sessions->screen($this->team, 'second')['actor'])->toBeNull();
    $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $bill, 'visit_ended_at' => null])
        ->assertDatabaseHas('order_lines', ['bill_id' => $bill, 'quantity' => 2, 'round_id' => null]);
})->with(['the password changes' => [true], 'the session expires' => [false]]);

it('serializes cancellation with :dataset on the same visit', function (string $first, string $waiting) {
    [$sessions, $screens, $bill, $product, $key, $table] = openOrderOnTwoTerminals($this->team);
    $submit = fn (OrderInput $order) => $sessions->screen($this->team, 'first', $screens['first'], order: $order)['actor']['orders'];
    $draft = $submit(new OrderInput($bill, OrderAction::Add, product: $product->id, quantity: 1, operation: (string) Str::uuid()));
    $review = $waiting === 'send' ? $draft['review'] : $draft['cancellationReview'];
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, $waiting, [$this->team->id, 'second', $screens['second'], $bill, $key, $review]], JSON_THROW_ON_ERROR));
    $change = match ($first) {
        'guests' => new Seating($table->id, 7, $bill, 2),
        'send' => new OrderInput($bill, OrderAction::Send, review: $draft['review']),
        'edit' => new OrderInput($bill, OrderAction::Edit, line: $draft['draft']->sole()->id, version: 1, quantity: 3, operation: (string) Str::uuid()),
        'cancel' => new OrderInput($bill, OrderAction::Cancel, review: $draft['cancellationReview'], reason: BillCancellationReason::DuplicateSeating),
    };
    $result = afterLockedChange(fn () => DB::table('bills')->where('id', $bill)->lockForUpdate()->sole(), $worker, function () use ($submit, $change, $sessions, $screens) {
        if ($change instanceof Seating) {
            expect($sessions->screen($this->team, 'first', $screens['first'], $change)['actor']['result'])->toBe('updated');
        } else {
            expect($submit($change))->not->toHaveKey('issue');
        }
    });
    if ($first === 'cancel') {
        expect($result)->toBe('unavailable');
        $this->assertDatabaseCount('bill_cancellations', 1)->assertDatabaseEmpty('order_lines')->assertDatabaseEmpty('order_rounds');
    } else {
        expect($result)->toBe('bill-changed');
        $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $bill, 'visit_ended_at' => null, 'guest_count' => $first === 'guests' ? 7 : 2])
            ->assertDatabaseHas('order_lines', ['bill_id' => $bill, 'quantity' => $first === 'edit' ? 3 : 1])
            ->assertDatabaseCount('order_rounds', $first === 'send' ? 1 : 0);
    }
})->with([
    'a guest correction committed first' => ['guests', 'cancel'],
    'an edit committed first' => ['edit', 'cancel'],
    'a first round committed first' => ['send', 'cancel'],
    'a waiting first round' => ['cancel', 'send'],
    'another confirmation' => ['cancel', 'cancel'],
]);

it('charges a reviewed round once when two terminals send it concurrently', function () {
    [$sessions, $screens, $bill, $product, $key, $table] = openOrderOnTwoTerminals($this->team);
    $submit = fn (OrderInput $order) => $sessions->screen($this->team, 'first', $screens['first'], order: $order)['actor']['orders'];
    $operation = (string) Str::uuid();
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'add', [$this->team->id, 'second', $screens['second'], $bill, $key, $product->id, $operation]], JSON_THROW_ON_ERROR));
    $review = afterLockedChange(fn () => DB::table('bills')->where('id', $bill)->lockForUpdate()->sole(), $worker, function () use ($submit, $bill, $product, $operation) {
        $submit(new OrderInput($bill, OrderAction::Add, product: $product->id, quantity: 2, operation: $operation));
    });
    $this->assertDatabaseCount('order_lines', 1)->assertDatabaseCount('order_operations', 1);
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'send', [$this->team->id, 'second', $screens['second'], $bill, $key, $review]], JSON_THROW_ON_ERROR));
    $result = afterLockedChange(fn () => DB::table('bills')->where('id', $bill)->lockForUpdate()->sole(), $worker, function () use ($submit, $bill, $review, $sessions, $screens, $table) {
        $correction = new Seating($table->id, 4, $bill, 2);
        expect($sessions->screen($this->team, 'first', $screens['first'], $correction)['actor']['result'])->toBe('updated');
        expect($submit(new OrderInput($bill, OrderAction::Send, review: $review))['sent'])->toBe(1);
    });
    expect(json_decode($result, true))->toBe([1, '240.00']);
    $this->assertDatabaseHas('bills', ['id' => $bill, 'guest_count' => 4])->assertDatabaseCount('guest_count_changes', 1);
    $this->assertDatabaseCount('order_rounds', 1)->assertDatabaseCount('preparation_requests', 1)->assertDatabaseHas('branch_order_numbers', ['last_number' => 1]);

    foreach ([OrderAction::RequestPayment, OrderAction::Discard] as $action) {
        $review = $submit(new OrderInput($bill, OrderAction::View))['checkoutReview'];
        $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
        $worker->setInput(json_encode([$this->schema, $action->value, [$this->team->id, 'second', $screens['second'], $bill, $key, $review]], JSON_THROW_ON_ERROR));
        $result = afterLockedChange(fn () => DB::table('bills')->where('id', $bill)->lockForUpdate()->sole(), $worker, function () use ($submit, $bill, $product) {
            $submit(new OrderInput($bill, OrderAction::Add, product: $product->id, quantity: 1, operation: (string) Str::uuid()));
        });
        expect($result)->toBe('bill-changed');
    }
    $this->assertDatabaseEmpty('bill_checkout_events')->assertDatabaseCount('order_lines', 3);
});

it('returns the winning visit when two terminals open the same table concurrently', function () {
    $key = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $key]);
    $branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $branch->forceFill(['table_service' => true])->save();
    $table = $branch->tables()->create(['name' => '5']);
    $table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
    $sessions = app(TerminalSessions::class);
    $pins = app(ServicePinStore::class);
    $pins->replace($this->team->memberships()->sole(), '047293');
    $waiter = $this->team->memberships()->create(['user_id' => $this->employee->id]);
    $pins->replace($waiter, '731905');
    $definition = new RoleDefinition($this->team->id, 'Mesero', RoleTemplate::CustomService,
        array_fill_keys(['service:access', 'floor:view', 'bills:open', 'bills:view'], ['scope' => 'named_branches', 'branches' => [$branch->id]]));
    $role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->team, $this->owner, $this->employee, $role);
    foreach (['first' => [$this->employee, '731905'], 'second' => [$this->owner, '047293']] as $proof => [$user, $pin]) {
        ServiceTerminal::forceCreate(['name' => $proof, 'branch_id' => $branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', $proof)]);
        $selection = array_column($sessions->screen($this->team, $proof)['names'], 'selection', 'name')[$user->name];
        expect($sessions->unlock($this->team, $proof, $selection, $pin))->toBeTrue();
        $screens[$proof] = $sessions->screen($this->team, $proof)['actor']['screen'];
    }
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'seat', [$this->team->id, 'second', $screens['second'], $table->id, $key]], JSON_THROW_ON_ERROR));
    $result = afterLockedChange(function () use ($sessions, $screens, $table) {
        $actor = $sessions->screen($this->team, 'first', $screens['first'], new Seating($table->id, 7, seatingVersion: 0))['actor'];
        expect($actor['opened'])->toBeTrue();
    }, $worker, fn () => $this->assertDatabaseCount('bills', 1));
    $bill = DB::table('bills')->sole();
    expect($bill->waiter_id)->toBe($waiter->id)->and($bill->opened_by)->toBe($waiter->id)
        ->and(json_decode($result, true, flags: JSON_THROW_ON_ERROR))->toBe([false, $bill->id, 7, $this->employee->name]);
});

it('never applies a waiting :dataset to a different employee session', function (string $action) {
    $key = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $key]);
    $branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    ServiceTerminal::forceCreate(['name' => 'Desk', 'branch_id' => $branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', 'proof')]);
    $pins = app(ServicePinStore::class);
    $pins->replace($this->team->memberships()->sole(), '047293');
    $pins->replace($this->team->memberships()->create(['user_id' => $this->employee->id]), '731905');
    $this->roles->assign($this->team, $this->owner, $this->employee, $this->service);
    $sessions = app(TerminalSessions::class);
    $names = fn () => array_column($sessions->screen($this->team, 'proof')['names'], 'selection', 'name');
    $selection = $names()[$this->employee->name];
    if ($action === 'activity') {
        expect($sessions->unlock($this->team, 'proof', $selection, '731905'))->toBeTrue();
        $selection = $sessions->screen($this->team, 'proof')['actor']['screen'];
    }
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, $action, [$this->team->id, 'proof', $selection, '731905', $key]], JSON_THROW_ON_ERROR));
    $result = afterLockedChange($this->team, $worker, function () use ($sessions, $action, $selection, $names) {
        if ($action === 'activity') {
            $sessions->lock($this->team, 'proof', $selection);
        }
        expect($sessions->unlock($this->team, 'proof', $names()[$this->owner->name], '047293'))->toBeTrue();
    });
    expect($result)->toBe('denied')->and($sessions->screen($this->team, 'proof')['actor']['name'])->toBe($this->owner->name);
})->with(['unlock', 'activity']);

it('denies a waiting terminal unlock when the owner :dataset the branch first', function (string $action, string $field) {
    $key = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $key]);
    $branch = $this->team->createPendingBranch('north', 'North');
    $branch->update(['is_active' => true]);
    ServiceTerminal::forceCreate(['name' => 'Desk', 'branch_id' => $branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', 'proof')]);
    app(ServicePinStore::class)->replace($this->team->memberships()->sole(), '047293');
    $selection = app(TerminalSessions::class)->screen($this->team, 'proof')['names'][0]['selection'];
    $branches = $this->dashboardAs($this->owner, $this->team)->get(route('establishment.index', $this->team))->assertOk()->inertiaProps('branches');
    $revision = collect($branches)->sole('slug', 'north')[$field];
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'unlock', [$this->team->id, 'proof', $selection, '047293', $key]], JSON_THROW_ON_ERROR));
    $result = afterLockedChange($this->team, $worker, function () use ($branch, $action, $revision) {
        $this->post(route("establishment.$action", [$this->team, $branch->slug]), ['revision' => $revision, 'confirmed' => true, 'password' => 'password'])
            ->assertRedirect()->assertSessionHasNoErrors();
    });
    expect($result)->toBe('unavailable');
    $this->assertDatabaseEmpty('terminal_employee_sessions');
    $this->assertDatabaseEmpty('service_pin_retries');
})->with(['suspends' => ['suspend', 'suspensionRevision'], 'closes' => ['close', 'closureRevision']]);

it('rejects a correct PIN on a second terminal when the fifth failure commits first', function () {
    $key = base64_encode(random_bytes(32));
    config(['auth.service_pin_keys' => $key]);
    $member = $this->team->memberships()->sole();
    app(ServicePinStore::class)->replace($member, '047293');
    $branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $sessions = app(TerminalSessions::class);
    foreach (['one', 'two'] as $proof) {
        ServiceTerminal::forceCreate(['name' => $proof, 'branch_id' => $branch->id, 'authorized_at' => now(), 'credential_hash' => hash('sha256', $proof)]);
        $selection[$proof] = $sessions->screen($this->team, $proof)['names'][0]['selection'];
    }
    $fail = fn () => expect($sessions->unlock($this->team, 'one', $selection['one'], '718293'))->toBeFalse();
    for ($i = 0; $i < 4; $i++) {
        $fail();
    }
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'unlock', [$this->team->id, 'two', $selection['two'], '047293', $key]], JSON_THROW_ON_ERROR));
    expect(afterLockedChange($member, $worker, $fail))->toBe('rejected');
    $this->assertDatabaseEmpty('terminal_employee_sessions');
    $this->assertDatabaseHas('service_pin_retries', ['membership_id' => $member->id, 'failures' => 5]);
});

it('leaves no usable approval when :dataset wins the race in the same browser', function (bool $confirmFirst) {
    // Both posts otherwise contend on the traffic counter before they reach the approval.
    config(['session.driver' => 'database', 'terminal' => []]);
    $login = $this->post('https://localhost/login', ['email' => $this->owner->email, 'password' => 'password'])->assertRedirect();
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['single-use']))])->save();
    $cookie = $login->getCookie(config('session.cookie'), decrypt: false);
    $binding = app(DashboardAccess::class)->restaurantBinding($this->team);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => csrf_token(), 'X-Dashboard-Context' => $binding]);
    $branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north']);
    $url = "https://localhost/{$this->team->slug}/branches/{$branch->id}/terminals";
    $pairing = app(TerminalPairing::class);
    $browser = hash('sha256', 'screen');
    $stage = $pairing->start($browser);
    $data = ['name' => 'Desk', 'code' => $stage['code']];
    $revision = $this->postJson("$url/pair", $data)->assertOk()->assertJsonPath('requires_mfa', true)->json('revision');
    $confirm = ["$url/confirm", $data + ['revision' => $revision, 'identifier' => $pairing->pending($browser)['identifier'],
        'password' => 'password', 'recovery_code' => 'single-use', 'confirmed' => true]];
    $enter = ['https://localhost/terminal/enter', ['confirmed' => true]];
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $args = [...($confirmFirst ? $enter : $confirm), $cookie->getValue(), csrf_token(), $binding];
    $worker->setInput(json_encode([$this->schema, 'post', $args], JSON_THROW_ON_ERROR));

    if ($confirmFirst) {
        Event::fake([RecoveryCodeReplaced::class]);
        $result = afterLockedChange(fn () => $this->postJson(...$confirm)->assertOk(), $worker,
            fn () => expect($pairing->pending($browser)['review']['revision'])->toBe($revision), waitingOn: 'terminal_approval_sessions');
        Event::assertDispatchedOnce(RecoveryCodeReplaced::class);
        $codes = $this->owner->fresh()->recoveryCodes();
        expect($codes)->toHaveCount(1)->and($codes[0])->toBeString()->not->toBeEmpty()->not->toBe('single-use');
    } else {
        // The other tab has already authenticated when it waits for the restaurant.
        $result = afterLockedChange($this->team, $worker, fn () => $this->postJson(...$enter)->assertNoContent(), waitingOn: 'teams');
        expect($this->owner->fresh()->recoveryCodes())->toBe(['single-use']);
    }

    expect(json_decode($result, true, flags: JSON_THROW_ON_ERROR))->toBe(['status' => $confirmFirst ? 204 : 409, 'replacements' => 0]);
    expect(fn () => $pairing->complete($browser, $stage['code'], $revision, $stage['proof']))->toThrow(HttpException::class);
    $this->assertDatabaseEmpty('service_terminals');
})->with(['entering terminal mode' => false, 'confirmation' => true]);

function approvedTerminalRenewal(Team $restaurant, User $owner): array
{
    $branch = $restaurant->branches()->create(['name' => 'North', 'slug' => 'north']);
    $browser = hash('sha256', 'screen');
    $device = ServiceTerminal::forceCreate(['browser_hash' => $browser, 'name' => 'Desk', 'branch_id' => $branch->id,
        'generation' => 'original', 'authorized_at' => now(), 'credential_hash' => hash('sha256', random_bytes(32))]);
    $pairing = app(TerminalPairing::class);
    $stage = $pairing->start($browser);
    $revision = app(DashboardAccess::class)->withAccess($restaurant, $owner, true, function ($actor, $restaurant) use ($browser, $pairing, $stage, $branch) {
        $review = fn ($confirmation) => $pairing->review($restaurant, $actor, $branch->id, $stage['code'], 'Desk', $confirmation);
        $revision = $review([])['revision'];
        $review(['identifier' => $pairing->pending($browser)['identifier'], 'password' => 'password', 'revision' => $revision]);

        return $revision;
    }, true);

    return [$device, ['browser' => $browser, 'code' => $stage['code'], 'revision' => $revision, 'proof' => $stage['proof']]];
}

it('rejects a competing renewal after :dataset commits first', function (string $change) {
    [$device, $renewal] = approvedTerminalRenewal($this->team, $this->owner);
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $worker->setInput(json_encode([$this->schema, 'renew', $renewal], JSON_THROW_ON_ERROR));
    $result = afterLockedChange($this->team, $worker, function () use ($renewal, $device, $change) {
        if ($change === 'renewal') {
            app(TerminalPairing::class)->complete(...$renewal);
        } else {
            $target = route('terminals.revoke', [$this->team, $device->branch_id, $device->id]);
            $revision = $this->dashboardAs($this->owner, $this->team)->getJson($target.'/revocation')->assertOk()->json('revision');
            $this->deleteJson($target, ['confirmed' => true, 'revision' => $revision])->assertOk()->assertJsonPath('status', 'revoked');
        }
    });
    expect($result)->toBe('denied')->and(ServiceTerminal::sole()->credential_hash)->toBe($change === 'renewal' ? hash('sha256', $renewal['proof']) : null);
})->with(['renewal', 'revocation']);

it('rejects a waiting revocation when renewal rotates the terminal credential first', function () {
    [$device, $renewal] = approvedTerminalRenewal($this->team, $this->owner);
    $binding = app(DashboardAccess::class)->restaurantBinding($this->team);
    $revision = app(TerminalAdministration::class)->revocation($this->team, $this->owner, $device->branch_id, $device->id, $binding)['revision'];
    $worker = new Process([PHP_BINARY, base_path('tests/Support/terminal-worker.php')]);
    $args = [$this->team->id, $this->owner->id, $device->branch_id, $device->id, $binding, $revision];
    $worker->setInput(json_encode([$this->schema, 'revoke', $args], JSON_THROW_ON_ERROR));

    $result = afterLockedChange($this->team, $worker, fn () => app(TerminalPairing::class)->complete(...$renewal));

    expect($result)->toBe('stale')->and($device->refresh()->revoked_at)->toBeNull()
        ->and($device->browser_hash)->toBe($renewal['browser'])
        ->and($device->credential_hash)->toBe(hash('sha256', $renewal['proof']));
});

it('rechecks a waiting invitation response after :dataset commits', function (string $change, string $status) {
    $actor = $this->owner;
    $coworker = User::factory()->create();
    $this->team->members()->attach($coworker);
    $this->roles->assign($this->team, $this->owner, $coworker, $this->admin);
    $other = app(CreateTeam::class)->handle($coworker, 'Casa Sur');
    $this->freshAccountAs($coworker);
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
            'withdrawal' => $this->dashboardAs($this->owner, $this->team)->withdrawRestaurant($this->team),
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
    expect(app(DashboardAccess::class)->withAccess($other, $coworker, false, fn (User $user) => $user->id))->toBe($coworker->id);
})->with([
    'loss and restoration of delegation' => ['restoration', 'cancelled'],
    'restaurant withdrawal' => ['withdrawal', 'cancelled'],
    'role replacement' => ['replacement', 'pending'],
    'ownership change' => ['owner', 'cancelled'],
    'deadline' => ['expiry', 'expired'],
    'another acceptance' => ['acceptance', 'accepted'],
    'a decline' => ['decline', 'declined'],
]);

it('does not restore inactive employment when :dataset wins the lock before acceptance', function (EmploymentAction $action) {
    $member = $this->team->memberships()->create(['user_id' => $this->employee->id, 'status' => EmploymentStatus::Inactive]);
    $manage = route('reactivation.edit', [$this->team, $member->id]);
    $page = $this->dashboardAs($this->owner, $this->team)->get($manage)->assertOk();
    $this->post($manage, ['action' => 'send', 'roles' => [$this->service->id], 'attempt' => $page->inertiaProps('attempt'),
        'revision' => $page->inertiaProps('revision')])->assertSessionHasNoErrors();
    $url = route('reactivation-response.show', EmployeeReactivation::sole()->id);
    $revision = $this->actingAs($this->employee)->get($url)->inertiaProps('revision');
    $result = respondAfter($this->team, $this->employee, $url, $revision, function () use ($member, $action) {
        app(EmploymentChanges::class)->record($this->team, $member, $action, (string) Str::uuid(), Str::random(64));
    });
    expect($result)->toBe('redirect')->and($member->fresh()->status)->toBe(EmploymentStatus::Terminated)
        ->and(EmployeeReactivation::sole()->status)->toBe('cancelled');
    $this->assertDatabaseCount('employment_changes', 1);
    $this->assertDatabaseCount('departure_owner_notices', $action === EmploymentAction::Depart ? 1 : 0);
    $this->assertDatabaseMissing('reactivation_notices', ['event' => 'accepted']);
    $this->assertDatabaseEmpty('role_assignments');
})->with(['termination' => EmploymentAction::Terminate, 'voluntary departure' => EmploymentAction::Depart]);
