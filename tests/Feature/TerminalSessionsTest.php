<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\AccessPermission;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use App\Services\ServicePinStore;
use App\Services\TerminalAdministration;
use App\Services\TerminalSessions;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    config(['auth.service_pin_keys' => base64_encode(random_bytes(32))]);
    $this->time = CarbonImmutable::parse('2026-12-31 23:59:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->owner = User::factory()->create(['name' => 'Sonia']);
    $this->user = User::factory()->create(['name' => 'Luis']);
    $this->team = app(CreateTeam::class)->handle($this->owner, 'Casa');
    $this->branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $this->pins = app(ServicePinStore::class);
    $this->pins->replace($this->team->memberships()->sole(), '731905');
    $this->member = $this->team->memberships()->create(['user_id' => $this->user->id]);
    $this->pins->replace($this->member, '047293');
    $this->roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($this->team->id, 'Floor', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
    $this->role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->assign = fn () => $this->roles->assign($this->team, $this->owner, $this->user, $this->role);
    ($this->assign)();
    foreach (['first', 'second'] as $key) {
        ServiceTerminal::forceCreate(['branch_id' => $this->branch->id, 'name' => $key, 'authorized_at' => $this->time, 'credential_hash' => hash('sha256', $key)]);
    }
    $this->sessions = app(TerminalSessions::class);
    $this->screen = fn ($key = 'first', $version = null) => $this->sessions->screen($this->team, $key, $version);
    $this->unlock = function ($key = 'first', $name = 'Luis', $pin = '047293') {
        $names = array_column(($this->screen)($key)['names'], 'selection', 'name');

        return $this->sessions->unlock($this->team, $key, $names[$name], $pin);
    };
    $this->openOwnerVisit = function () {
        $this->branch->forceFill(['table_service' => true])->save();
        $table = $this->branch->tables()->create(['name' => '5']);
        $table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
        $browser = bin2hex(random_bytes(32));
        ServiceTerminal::where('name', 'first')->update(['browser_hash' => hash('sha256', $browser), 'generation' => 'original']);
        $this->withCredentials()->withCookies(['__Host-mechero_terminal_mode' => $browser, '__Host-mechero_device_original' => 'first']);
        $this->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf']);
        ($this->unlock)('first', 'Sonia', '731905');
        $screen = ($this->screen)()['actor']['screen'];
        $visit = $this->postJson('https://localhost/terminal/bills', compact('screen') + ['table' => $table->id, 'guests' => 2, 'seatingVersion' => 0])
            ->assertJsonPath('actor.opened', true)->json('actor.tables.0.visit.historyId');

        return [$screen, $visit, $table];
    };
});

it('binds ticket polling to an unlocked screen without renewing it or granting Service entry', function () {
    $stations = $this->branch->ticketStations();
    $definition = new RoleDefinition($this->team->id, 'General', RoleTemplate::CustomService, [
        'tickets:view' => ['scope' => 'named_branches', 'branches' => [$this->branch->id], 'stations' => $stations],
    ]);
    $role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->team, $this->owner, $this->user, $role);
    ($this->unlock)();
    $actor = ($this->screen)()['actor'];
    expect($actor['sections'])->toBe(['Preparación'])->and($actor)->not->toHaveKey('tables');
    $poll = fn () => $this->sessions->screen($this->team, 'first', $actor['screen'], stations: array_keys($stations));
    $this->time = $this->time->addSeconds(119);
    expect($poll()['actor'])->toBe(['tickets' => []]);
    $this->time = $this->time->addSecond();
    expect($poll()['actor'])->toBeNull();
    ($this->unlock)();
    expect($poll)->toThrow(HttpException::class);
    $this->roles->remove($this->team, $this->owner, $this->user, $this->role);
    expect(($this->screen)()['actor'])->toBeNull()->and(array_column(($this->screen)()['names'], 'name'))->not->toContain('Luis');
});

it('reads the entire active visit across midnight without mixing branches or reusing history at the same table', function () {
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    foreach ([$this->branch, $south] as $branch) {
        $branch->forceFill(['table_service' => true, 'time_zone' => 'UTC'])->save();
        $branch->tables()->create(['name' => '5'])->forceFill(['applied_at' => now(), 'is_active' => true])->save();
    }
    $table = $this->branch->tables()->sole();
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->owner->email, 'password');
    $this->withCredentials()->withCookie('__Host-mechero_personal_service', $credential);
    $base = "https://localhost/service/{$this->team->slug}/branches";
    $url = "$base/{$this->branch->id}/bills";
    $other = "$base/$south->id/bills";
    $session = $this->get("$base/{$this->branch->id}")->assertOk()->inertiaProps('session');
    $this->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf', 'X-Service-Session' => $session]);
    $visit = $this->postJson($url, ['table' => $table->id, 'guests' => 2, 'seatingVersion' => 0])->assertJsonPath('opened', true)->json('tables.0.visit.historyId');
    $away = $this->postJson($other, ['table' => $south->tables()->sole()->id, 'guests' => 9, 'seatingVersion' => 0])->assertJsonPath('opened', true)->json('tables.0.visit.historyId');
    $history = "$url/$visit/history";
    $this->getJson($history, ['X-Service-Session' => 'previous'])->assertConflict();
    $this->getJson("$base/9223372036854775808/bills/$visit/history")->assertNotFound();
    $this->getJson("$base/9223372036854775808/bills")->assertNotFound();
    $this->getJson("$base/0{$this->branch->id}/bills/$visit/history")->assertNotFound();
    $this->getJson("$url/9223372036854775808/history")->assertNotFound();
    $this->getJson("$url/0/history")->assertNotFound();
    $this->getJson("$url/".PHP_INT_MAX.'/history')->assertForbidden();
    $this->getJson("$other/$visit/history")->assertForbidden();
    $this->getJson("$url/$away/history")->assertForbidden();
    $this->getJson("$other/$away/history")->assertOk()->assertJsonPath('opening.guests', 9)->assertJsonPath('changes', []);

    $this->time = $this->time->addSeconds(30);
    $this->postJson($url, ['table' => $table->id, 'visit' => $visit, 'previous' => 2, 'guests' => 4])->assertJsonPath('updated', true);
    $this->time = $this->time->addMinute();
    $this->postJson($url, ['table' => $table->id, 'visit' => $visit, 'previous' => 4, 'guests' => 3])->assertJsonPath('updated', true);
    $table->forceFill(['is_active' => false])->save();
    $this->getJson($url)->assertJsonPath('tables.0.visit.historyId', $visit)->assertJsonPath('tables.0.visit.inactive', true);
    $this->getJson($history)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
        'table' => '5', 'timeZone' => 'UTC',
        'opening' => ['time' => '2026-12-31T23:59:00.123456Z', 'employee' => 'Sonia', 'waiter' => 'Sonia', 'guests' => 2],
        'changes' => [
            ['time' => '2026-12-31T23:59:30.123456Z', 'employee' => 'Sonia', 'from' => 2, 'to' => 4],
            ['time' => '2027-01-01T00:00:30.123456Z', 'employee' => 'Sonia', 'from' => 4, 'to' => 3],
        ],
    ]);
    $orders = "$base/{$this->branch->id}/orders";
    $review = $this->postJson($orders, ['bill' => $visit, 'action' => 'view'])->assertOk()->json('cancellationReview');
    $this->postJson($orders, ['bill' => $visit, 'action' => 'cancel', 'review' => $review, 'reason' => 'duplicate-seating'])
        ->assertJsonPath('cancelled', true)->assertJsonPath('floor.tables', []);
    $this->getJson($history)->assertForbidden();
    $table->forceFill(['is_active' => true])->save();
    $version = $this->getJson($url)->assertOk()->json('tables.0.seatingVersion');
    $next = $this->postJson($url, ['table' => $table->id, 'guests' => 6, 'seatingVersion' => $version])->assertJsonPath('opened', true)->json('tables.0.visit.historyId');
    $this->getJson($history)->assertForbidden();
    $this->getJson("$url/$next/history")->assertOk()->assertJsonPath('opening.guests', 6)->assertJsonPath('changes', []);
    $this->assertDatabaseCount('guest_count_changes', 2);
});

it('rejects null characters anywhere in a terminal cancellation note before trimming', function () {
    [$screen, $bill] = ($this->openOwnerVisit)();
    $this->team->forceFill(['currency' => 'MXN'])->save();
    $product = $this->team->products()->create(['name' => 'Water', 'category_id' => $this->team->categories()->create(['name' => 'Drinks'])->id, 'price' => '10', 'currency' => 'MXN']);
    $product->publish($product->draftRevision());
    $orders = 'https://localhost/terminal/orders';
    $review = $this->postJson($orders, compact('screen', 'bill') + [
        'action' => 'add', 'operation' => (string) Str::uuid(), 'product' => $product->id, 'quantity' => 1, 'note' => '  No ice ',
    ])->assertOk()->json('actor.orders.cancellationReview');
    $cancel = compact('screen', 'bill', 'review') + ['action' => 'cancel', 'reason' => 'other'];
    foreach (["Patio\0", "\0Patio", "Pa\0tio"] as $note) {
        $this->postJson($orders, $cancel + compact('note'))->assertUnprocessable()->assertJsonValidationErrors('note');
    }
    $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $bill, 'visit_ended_at' => null])
        ->assertDatabaseHas('order_lines', ['bill_id' => $bill, 'round_id' => null, 'note' => 'No ice']);
    $this->postJson($orders, $cancel + ['note' => ' Patio '])->assertJsonPath('actor.orders.cancelled', true);
    $this->assertDatabaseHas('bill_cancellations', ['bill_id' => $bill, 'note' => 'Patio']);
});

it('rechecks the current assignment, role and terminal screen on every history read without extending the session', function () {
    [$owner, $visit, $table] = ($this->openOwnerVisit)();
    $url = 'https://localhost/terminal/bills';
    $history = "$url/$visit/history";
    $this->getJson($history)->assertUnprocessable();
    $this->getJson("$url/9223372036854775808/history?screen=$owner")->assertNotFound();
    $this->getJson("$url/0/history?screen=$owner")->assertNotFound();
    $this->getJson("$url/".PHP_INT_MAX."/history?screen=$owner")->assertForbidden();
    $this->getJson("$history?screen=$owner")->assertOk()->assertJsonPath('opening.employee', 'Sonia');
    $this->sessions->lock($this->team, 'first', $owner);
    ($this->unlock)();
    $screen = ($this->screen)()['actor']['screen'];
    $read = fn () => $this->getJson("$history?screen=$screen");
    $grant = function (string $permission) {
        $definition = new RoleDefinition($this->team->id, $permission, RoleTemplate::CustomService, [
            $permission => ['scope' => 'named_branches', 'branches' => [$this->branch->id]],
        ]);
        $role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $this->roles->assign($this->team, $this->owner, $this->user, $role);

        return $role;
    };
    $grant('floor:view');
    $grant('bills:view');
    $read()->assertForbidden();
    $own = $grant('bills:view-own-history');
    $read()->assertForbidden();
    expect(($this->screen)()['actor']['tables'][0]['visit'])->not->toHaveKey('historyId');
    $any = $grant('bills:view-any-history');
    $read()->assertOk();
    $this->getJson("$history?screen=$owner")->assertConflict();
    $this->roles->remove($this->team, $this->owner, $this->user, $any);
    $read()->assertForbidden();
    DB::table('bills')->where('id', $visit)->update(['waiter_id' => $this->member->id]);
    $read()->assertOk()->assertJsonPath('opening.waiter', 'Sonia');
    $edit = ['screen' => $screen, 'table' => $table->id, 'visit' => $visit, 'previous' => 2, 'guests' => 3];
    $this->postJson($url, $edit)->assertForbidden();
    $this->roles->remove($this->team, $this->owner, $this->user, $own);
    $read()->assertForbidden();
    $this->roles->assign($this->team, $this->owner, $this->user, $any);
    $this->postJson($url, $edit)->assertForbidden();
    $grant('bills:update-guests');
    $this->postJson($url, $edit)->assertJsonPath('actor.updated', true);
    DB::table('bills')->where('id', $visit)->update(['waiter_id' => DB::raw('opened_by')]);
    $this->time = $this->time->addSeconds(119);
    $read()->assertOk()->assertJsonPath('opening.waiter', 'Sonia')->assertJsonPath('changes.0.employee', 'Luis');
    $this->time = $this->time->addSecond();
    $read()->assertConflict();
    $this->assertDatabaseCount('guest_count_changes', 1)->assertDatabaseHas('bills', ['id' => $visit, 'guest_count' => 3]);
});

it('corrects only the assigned open visit with a current branch grant and employee session', function () {
    $this->branch->forceFill(['table_service' => true])->save();
    $table = $this->branch->tables()->create(['name' => '5']);
    $table->forceFill(['applied_at' => now(), 'is_active' => true, 'capacity' => 3])->save();
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $grant = function (string $name, array $permissions, int $branch) {
        $definition = new RoleDefinition($this->team->id, $name, RoleTemplate::CustomService,
            array_fill_keys($permissions, ['scope' => 'named_branches', 'branches' => [$branch]]));
        $role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $this->roles->assign($this->team, $this->owner, $this->user, $role);

        return $role;
    };
    $grant('Seat', ['floor:view', 'bills:open'], $this->branch->id);
    $grant('South floor', ['floor:view'], $south->id);
    $south->forceFill(['table_service' => true])->save();
    $grant('South corrections', ['bills:update-guests'], $south->id);
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->user->email, 'password');
    $this->withCredentials()->withCookie('__Host-mechero_personal_service', $credential);
    $url = "https://localhost/service/{$this->team->slug}/branches/{$this->branch->id}";
    $session = $this->get($url)->assertOk()->inertiaProps('session');
    $this->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf', 'X-Service-Session' => $session]);
    $this->postJson("$url/bills", ['table' => $table->id, 'guests' => 2, 'seatingVersion' => 0])->assertJsonPath('opened', true)->assertJsonMissingPath('tables.0.visit.editableId');
    $bill = (array) DB::table('bills')->sole();
    $edit = ['table' => $table->id, 'visit' => $bill['id'], 'previous' => 2, 'guests' => 4];
    $this->postJson("$url/bills", $edit)->assertForbidden();
    $role = $grant('Corrections', ['bills:update-guests'], $this->branch->id);
    $this->getJson("$url/bills")->assertJsonPath('tables.0.visit.editableId', $bill['id'])->assertJsonMissingPath('tables.0.bill');
    $this->postJson("https://localhost/service/{$this->team->slug}/branches/{$south->id}/bills", $edit)->assertJsonPath('updated', false);
    foreach (['previous' => null, 'visit' => null, 'guests' => 2, 'seatingVersion' => 0] as $field => $invalid) {
        $this->postJson("$url/bills", [$field => $invalid] + $edit)->assertUnprocessable();
    }
    $this->postJson("$url/bills", ['visit' => $bill['id'] + 1] + $edit)->assertJsonPath('updated', false);
    $this->postJson("$url/bills", $edit, ['X-Service-Session' => 'old'])->assertConflict();
    $this->time = $this->time->addSeconds(30);
    $this->postJson("$url/bills", $edit)->assertJsonPath('updated', true)->assertJsonPath('tables.0.visit.guests', 4);
    $this->postJson("$url/bills", ['guests' => 8] + $edit)->assertJsonPath('updated', false);
    expect((array) DB::table('bills')->sole())->toBe(array_replace($bill, ['guest_count' => 4]));
    $this->assertDatabaseHas('guest_count_changes', ['bill_id' => $bill['id'], 'changed_by' => $this->member->id,
        'previous_count' => 2, 'new_count' => 4, 'changed_at' => $this->time->format('Y-m-d H:i:s.u')]);

    ($this->unlock)();
    $screen = ($this->screen)()['actor']['screen'];
    $browser = bin2hex(random_bytes(32));
    ServiceTerminal::where('name', 'first')->update(['browser_hash' => hash('sha256', $browser), 'generation' => 'original']);
    $this->withCookies(['__Host-mechero_terminal_mode' => $browser, '__Host-mechero_device_original' => 'first']);
    $terminal = 'https://localhost/terminal/bills';
    $input = ['screen' => $screen, 'previous' => 4, 'guests' => 5] + $edit;
    $this->roles->remove($this->team, $this->owner, $this->user, $role);
    $this->postJson($terminal, $input)->assertForbidden();
    $this->roles->assign($this->team, $this->owner, $this->user, $role);
    $this->postJson($terminal, $input)->assertJsonPath('actor.updated', true)->assertJsonPath('actor.tables.0.visit.guests', 5);
    $input = ['previous' => 5, 'guests' => 6] + $input;
    $this->sessions->lock($this->team, 'first', $screen);
    ($this->unlock)('first', 'Sonia', '731905');
    $this->postJson($terminal, $input)->assertConflict();
    $owner = ($this->screen)()['actor'];
    $this->postJson($terminal, ['screen' => $owner['screen']] + $input)->assertJsonPath('actor.updated', false)->assertJsonMissingPath('actor.tables.0.visit.editableId');
    DB::table('bills')->update(['waiter_id' => $this->team->memberships()->where('user_id', $this->owner->id)->sole()->id]);
    $this->sessions->lock($this->team, 'first', $owner['screen']);
    ($this->unlock)();
    $this->postJson($terminal, ['screen' => ($this->screen)()['actor']['screen']] + $input)->assertJsonPath('actor.updated', false);
    $this->assertDatabaseCount('guest_count_changes', 2)->assertDatabaseHas('bills', ['guest_count' => 5]);
});

it('checks opening and bill visibility separately at the current branch in both session modes', function () {
    $this->branch->forceFill(['table_service' => true])->save();
    $table = $this->branch->tables()->create(['name' => '5']);
    $table->forceFill(['applied_at' => now(), 'is_active' => true, 'capacity' => 4])->save();
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $other = $south->tables()->create(['name' => '5']);
    $other->forceFill(['applied_at' => now(), 'is_active' => true])->save();
    $grant = function (string $permission, int $branch) {
        $definition = new RoleDefinition($this->team->id, $permission, RoleTemplate::CustomService, [
            $permission => ['scope' => 'named_branches', 'branches' => [$branch]],
        ]);
        $role = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $this->roles->assign($this->team, $this->owner, $this->user, $role);

        return $role;
    };
    $grant('floor:view', $this->branch->id);
    $grant('bills:open', $south->id);
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->user->email, 'password');
    $this->withCredentials()->withCookie('__Host-mechero_personal_service', $credential);
    $url = "https://localhost/service/{$this->team->slug}/branches/{$this->branch->id}";
    $session = $this->get($url)->assertOk()->inertiaProps('session');
    $this->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf', 'X-Service-Session' => $session]);
    $input = ['table' => $table->id, 'guests' => 7, 'seatingVersion' => 0];
    $this->postJson("$url/bills", $input)->assertForbidden();
    $opening = $grant('bills:open', $this->branch->id);
    $this->postJson("$url/bills", ['table' => $table->id, 'guests' => 7])->assertJsonValidationErrors('seatingVersion');
    foreach ([-1, '0', true, 1.5] as $invalid) {
        $this->postJson("$url/bills", ['seatingVersion' => $invalid] + $input)->assertJsonValidationErrors('seatingVersion');
    }
    foreach ([0, -1, 1.5, true, 'two'] as $invalid) {
        $this->postJson("$url/bills", ['guests' => $invalid] + $input)->assertUnprocessable();
    }
    $this->postJson("$url/bills", ['table' => $other->id] + $input)->assertJsonPath('opened', false);
    $this->postJson("$url/bills", $input, ['X-Service-Session' => 'old'])->assertConflict();
    $this->getJson("$url/bills", ['X-Service-Session' => 'old'])->assertConflict();
    $this->getJson("$url/bills")->assertOk()->assertJsonCount(1, 'tables')->assertJsonPath('tables.0.seatingVersion', 0)->assertJsonMissingPath('tables.0.visit');
    $this->assertDatabaseEmpty('bills');
    $this->postJson("$url/bills", $input)->assertOk()->assertJsonPath('opened', true)
        ->assertJsonPath('tables.0.seatingVersion', 1)->assertJsonPath('tables.0.visit.guests', 7)->assertJsonMissingPath('tables.0.bill');
    $this->postJson("$url/bills", ['seatingVersion' => 1] + $input)->assertJsonPath('opened', false)->assertJsonPath('tables.0.seatingVersion', 1);
    $this->roles->remove($this->team, $this->owner, $this->user, $opening);
    $this->getJson("$url/bills")->assertJsonPath('canOpen', false)->assertJsonPath('tables.0.seatingVersion', 1)
        ->assertJsonPath('tables.0.visit.guests', 7)->assertJsonMissingPath('tables.0.bill');
    $this->postJson("$url/bills", ['seatingVersion' => 1] + $input)->assertForbidden();
    expect(($this->unlock)())->toBeTrue();
    $actor = ($this->screen)()['actor'];
    expect($actor['tables'][0])->not->toHaveKey('bill');
    $details = $grant('bills:view', $this->branch->id);
    $this->time = $this->time->addSeconds(75);
    $this->get($url)->assertInertia(fn ($page) => $page->where('canOpen', false)->where('tables.0.bill.waiter', 'Luis')->where('tables.0.visit.elapsed', 75));
    $browser = bin2hex(random_bytes(32));
    ServiceTerminal::where('name', 'first')->update(['browser_hash' => hash('sha256', $browser), 'generation' => 'original']);
    $this->withCookies(['__Host-mechero_terminal_mode' => $browser, '__Host-mechero_device_original' => 'first']);
    $terminal = 'https://localhost/terminal/bills';
    $this->postJson($terminal, ['screen' => $actor['screen']] + $input)->assertForbidden();
    $this->roles->assign($this->team, $this->owner, $this->user, $opening);
    $this->postJson($terminal, ['screen' => (string) Str::uuid()] + $input)->assertConflict();
    $this->postJson($terminal, ['screen' => $actor['screen'], 'guests' => 2] + $input)->assertOk()
        ->assertJsonPath('actor.opened', false)->assertJsonPath('actor.tables.0.bill.waiter', 'Luis')->assertJsonPath('actor.tables.0.visit.guests', 7);
    $this->assertDatabaseCount('bills', 1)->assertDatabaseHas('bills', ['opened_by' => $this->member->id, 'waiter_id' => $this->member->id]);
    $this->team->forceFill(['currency' => 'MXN'])->save();
    $product = $this->team->products()->create(['name' => 'Water', 'category_id' => $this->team->categories()->create(['name' => 'Drinks'])->id, 'price' => '10', 'currency' => 'MXN']);
    $product->publish($product->draftRevision());
    $add = ['action' => 'add', 'product' => $product->id, 'quantity' => 1, 'bill' => DB::table('bills')->sole()->id, 'operation' => (string) Str::uuid()];
    $orders = 'https://localhost/terminal/orders';
    $screen = ['screen' => $actor['screen']];
    $grant('orders:take', $south->id);
    $this->postJson($orders, $screen + $add)->assertForbidden();
    $cancel = ['action' => 'cancel', 'bill' => $add['bill'], 'review' => str_repeat('a', 64), 'reason' => 'opened-by-mistake'];
    $this->postJson($orders, $screen + $cancel)->assertForbidden();
    $taking = $grant('orders:take', $this->branch->id);
    $this->postJson($orders, ['screen' => (string) Str::uuid()] + $add)->assertConflict();
    $draft = $this->postJson($orders, $screen + $add)->assertOk()->assertJsonCount(1, 'actor.orders.draft')->json('actor.orders');
    expect($draft)->not->toHaveKey('cancellationReview');
    $this->postJson($orders, $screen + $cancel)->assertForbidden();
    foreach (['request-payment', 'discard', 'resume-ordering'] as $action) {
        $this->postJson($orders, $screen + ['action' => $action, 'bill' => $add['bill'], 'review' => $draft['review']])->assertForbidden();
    }
    $this->time = $this->time->addSeconds(2);
    $this->postJson($orders, $screen + $add + ['automatic_retry' => true])->assertOk()
        ->assertJsonPath('actor.remaining', 118000)->assertJsonCount(1, 'actor.orders.draft');
    $this->postJson($orders, $screen + $add)->assertOk()->assertJsonPath('actor.remaining', 120000);
    $this->assertDatabaseCount('order_operations', 1);
    $this->roles->remove($this->team, $this->owner, $this->user, $taking);
    $this->postJson($orders, $screen + $add)->assertForbidden();
    $this->postJson($orders, $screen + ['action' => 'remove', 'bill' => $add['bill'], 'line' => $draft['draft'][0]['id'], 'version' => 1, 'operation' => (string) Str::uuid()])->assertForbidden();
    $this->postJson($orders, $screen + ['action' => 'send', 'bill' => $add['bill'], 'review' => $draft['review']])->assertForbidden();
    $this->assertDatabaseCount('order_lines', 1)->assertDatabaseEmpty('order_rounds');

    $this->roles->assign($this->team, $this->owner, $this->user, $taking);
    $this->roles->remove($this->team, $this->owner, $this->user, $details);
    $area = $this->branch->workAreas()->make();
    $area->forceFill(['effective' => ['name' => 'Bar', 'active' => false], 'applied_at' => now()])->save();
    $this->branch->areaAssignments()->make()->forceFill(['restaurant_id' => $this->team->id, 'product_id' => $product->id, 'area_id' => $area->id, 'applied_at' => now()])->save();
    $send = $screen + ['action' => 'send', 'bill' => $add['bill'], 'review' => $draft['review']];
    $warnings = ['Bar is inactive. Sent Water to General preparation.'];
    $this->postJson($orders, $send)->assertOk()->assertJsonPath('actor.orders.sent', 1)
        ->assertJsonPath('actor.orders.warnings', $warnings)->assertJsonMissingPath('actor.orders.rounds');
    $area->forceFill(['effective' => ['name' => 'New bar', 'active' => true]])->save();
    $this->postJson($orders, $send)->assertOk()->assertJsonPath('actor.orders.alreadySent', 1)
        ->assertJsonPath('actor.orders.warnings', $warnings)->assertJsonMissingPath('actor.orders.rounds')->assertJsonMissingPath('actor.orders.total');
    $this->assertDatabaseCount('preparation_requests', 1)->assertDatabaseCount('order_rounds', 1);
    $this->time = $this->time->addSeconds(120);
    $this->postJson($orders, $send + ['automatic_retry' => true])->assertOk()->assertJsonPath('actor', null);
    $this->branch->update(['is_active' => false]);
    $this->postJson($terminal, ['screen' => $actor['screen']] + $input)->assertForbidden();
});

it('removes floor data from both live sessions when the last branch grant disappears', function () {
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    foreach ([$this->branch, $south] as $branch) {
        $branch->forceFill(['table_service' => true])->save();
        $branch->tables()->create(['name' => '2'])->forceFill([
            'applied_at' => now(), 'is_active' => true, 'capacity' => $branch === $south ? 8 : 4,
        ])->save();
    }
    $definition = new RoleDefinition($this->team->id, 'North reader', RoleTemplate::CustomService, [
        AccessPermission::ViewFloor->value => ['scope' => PermissionScope::NamedBranches->value, 'branches' => [$this->branch->id]],
    ]);
    $reader = $this->roles->create($this->team, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $this->roles->assign($this->team, $this->owner, $this->user, $reader);
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->user->email, 'password');
    $this->withCredentials()->withCookie('__Host-mechero_personal_service', $credential);
    $url = "https://localhost/service/{$this->team->slug}/branches";
    $tables = [['id' => $this->branch->tables()->sole()->id, 'name' => '2', 'capacity' => 4, 'zone' => null, 'seatingVersion' => 0]];
    $north = $this->get("$url/{$this->branch->id}")->assertInertia(fn ($page) => $page->where('tables', $tables));
    $this->get("$url/$south->id")->assertInertia(fn ($page) => $page->where('sections', [])->missing('tables'));
    expect(($this->unlock)())->toBeTrue();
    $actor = ($this->screen)()['actor'];
    expect($actor['tables'])->toBe($tables);

    $this->roles->remove($this->team, $this->owner, $this->user, $reader);
    $this->getJson('https://localhost/service-auth/session', [
        'X-Service-Session' => $north->inertiaProps('session'), 'X-Service-Destinations' => $north->inertiaProps('revision'),
    ])->assertStatus(412);
    $this->get("$url/{$this->branch->id}")->assertInertia(fn ($page) => $page->where('sections', [])->missing('tables'));
    foreach ([null, $actor['screen']] as $activity) {
        expect(($this->screen)('first', $activity)['actor'])->toMatchArray(['name' => 'Luis', 'sections' => []])->not->toHaveKey('tables');
    }
});

it('conceals terminal data and preserves retries when :dataset is unavailable', function (string $outage) {
    config(['app.debug' => true]);
    $browser = bin2hex(random_bytes(32));
    ServiceTerminal::where('name', 'first')->update(['browser_hash' => hash('sha256', $browser), 'generation' => 'original']);
    $this->withCredentials()->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf'])
        ->withCookies(['__Host-mechero_terminal_mode' => $browser, '__Host-mechero_device_original' => 'first']);
    $selection = ($this->screen)()['names'][0]['selection'];
    DB::table('service_pin_retries')->insert(['membership_id' => $this->member->id, 'failures' => 4]);
    if ($outage === 'database time') {
        $clock = Mockery::mock(DatabaseClock::class);
        $clock->allows('now')->andThrow(new LogicException('Untrusted diagnostic '.$this->user->email));
        $this->app->instance(DatabaseClock::class, $clock);
    } elseif ($outage === 'the PIN key') {
        config(['auth.service_pin_keys' => '']);
    } else {
        Schema::rename($outage, 'unavailable_table');
        if ($outage === 'service_terminals') {
            // This lookup precedes the application transaction. Isolate the failed statement on PostgreSQL.
            DB::beginTransaction();
        }
    }
    Log::spy();
    $this->postJson('https://localhost/terminal/unlock', ['selection' => $selection, 'service_pin' => '047293'])
        ->assertServiceUnavailable()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['message' => 'Terminal service is unavailable.']);
    if ($outage === 'service_terminals') {
        DB::rollBack();
    }
    Log::shouldHaveReceived('error')->once()->with('Terminal request failed.', Mockery::on(fn ($details) => array_keys($details) === ['operation', 'failure'] && $details['operation'] === 'terminal.unlock' && class_exists($details['failure'])));
    $this->assertDatabaseEmpty('terminal_employee_sessions');
    $this->assertDatabaseHas($outage === 'service_pin_retries' ? 'unavailable_table' : 'service_pin_retries', ['failures' => 4]);
})->with(['database time', 'service_terminals', 'service_pin_retries', 'the PIN key']);

it('only returns names to the bound terminal and requires same-origin actions for its current screen', function () {
    $url = 'https://localhost/terminal';
    $this->withCredentials()->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf']);
    $this->getJson("$url/screen")->assertConflict();
    $browser = bin2hex(random_bytes(32));
    ServiceTerminal::where('name', 'first')->update(['browser_hash' => hash('sha256', $browser), 'generation' => 'original']);
    $this->withCookie('__Host-mechero_terminal_mode', $browser);
    $this->getJson("$url/screen")->assertForbidden();
    $this->withCookie('__Host-mechero_device_original', 'first');
    $this->get("$url/service")->assertInertia(fn ($page) => $page->missing('auth')->missing('names')->missing('actor'));
    $listing = $this->getJson("$url/screen?restaurant=other&branch=999", ['X-Inertia-Partial-Data' => 'auth,names,employees'])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('branch', 'North')->json();
    expect(array_keys($listing))->toBe(['branch', 'restaurant', 'actor', 'names'])
        ->and(array_keys($listing['names'][0]))->toBe(['name', 'selection']);
    $input = ['selection' => $listing['names'][0]['selection'], 'service_pin' => '047293'];
    $this->postJson("$url/unlock", $input, ['Origin' => 'https://other.test'])->assertForbidden();
    $this->postJson("$url/unlock", $input, ['X-CSRF-TOKEN' => 'bad'])->assertStatus(419);
    $this->postJson("$url/unlock", ['service_pin' => ' 047293'] + $input)->assertUnprocessable();
    $this->postJson("$url/unlock", $input)->assertNoContent();
    $session = $this->getJson("$url/screen")->assertJsonPath('actor.name', 'Luis')->assertJsonPath('actor.sections', [])->assertJsonPath('names', [])->json('actor.screen');
    $this->postJson("$url/activity", ['screen' => (string) Str::uuid()])->assertConflict();
    $this->postJson("$url/lock", ['screen' => $session])->assertNoContent();
    $this->postJson("$url/unlock", $input)->assertUnprocessable()->assertContent('');
    $this->branch->update(['is_active' => false]);
    $this->getJson("$url/screen")->assertForbidden()->assertDontSee('Luis');
    $this->assertGuest();
});

it('requires the selected employee’s own PIN and shares a pause without affecting coworkers or other screens', function () {
    foreach (['first', 'second', 'first', 'second', 'first'] as $key) {
        expect(($this->unlock)($key, 'Luis', '731905'))->toBeFalse();
    }
    expect(($this->unlock)('second'))->toBeFalse()->and(($this->unlock)('first', 'Sonia', '731905'))->toBeTrue();
    $old = ($this->screen)()['actor'];
    expect($old['name'])->toBe('Sonia');
    $this->sessions->lock($this->team, 'first', $old['screen']);
    expect(($this->unlock)())->toBeFalse();
    $this->time = $this->time->addMinutes(5);
    expect(($this->unlock)())->toBeTrue()->and(($this->unlock)('second'))->toBeTrue();
    expect(fn () => $this->sessions->lock($this->team, 'first', $old['screen']))->toThrow(HttpException::class)
        ->and(fn () => ($this->screen)('first', $old['screen']))->toThrow(HttpException::class);
    $this->sessions->lock($this->team, 'first', ($this->screen)()['actor']['screen']);
    expect(($this->screen)()['actor'])->toBeNull()->and(($this->screen)('second')['actor']['name'])->toBe('Luis');
});

it('detaches only the revoked browser and ends only its employee session', function () {
    $first = ServiceTerminal::where('name', 'first')->sole();
    $first->forceFill(['browser_hash' => hash('sha256', 'browser'), 'generation' => 'original'])->save();
    expect(($this->unlock)())->toBeTrue()->and(($this->unlock)('second'))->toBeTrue();
    $other = ($this->screen)('second')['actor']['screen'];

    $target = route('terminals.revoke', [$this->team, $this->branch->id, $first->id]);
    $revision = $this->dashboardAs($this->owner, $this->team)->getJson($target.'/revocation')->assertOk()->json('revision');
    $this->deleteJson($target, ['confirmed' => true, 'revision' => $revision])->assertOk()->assertJsonPath('status', 'revoked');

    $this->assertDatabaseMissing('terminal_employee_sessions', ['terminal_id' => $first->id]);
    expect($first->refresh()->browser_hash)->toBeNull()->and($first->credential_hash)->toBeNull()
        ->and(fn () => ($this->screen)())->toThrow(HttpException::class)
        ->and(($this->screen)('second')['actor']['screen'])->toBe($other);
});

it('rolls back terminal revocation when ending the employee session fails', function () {
    $device = ServiceTerminal::where('name', 'first')->sole();
    $device->forceFill(['browser_hash' => hash('sha256', 'browser'), 'generation' => 'original'])->save();
    expect(($this->unlock)())->toBeTrue();
    $session = DB::table('terminal_employee_sessions')->sole();
    $terminals = app(TerminalAdministration::class);
    $revoke = fn (?Closure $confirm = null) => $terminals->revocation($this->team, $this->owner, $this->branch->id, $device->id, 'session', $confirm);
    $revision = $revoke()['revision'];
    $confirm = fn () => $revoke(fn () => $revision);

    Schema::create('session_holds', function (Blueprint $table) {
        $table->foreignId('terminal_id')->constrained('terminal_employee_sessions', 'terminal_id')->restrictOnDelete();
    });
    DB::table('session_holds')->insert(['terminal_id' => $device->id]);
    expect($confirm)->toThrow(QueryException::class);
    Schema::drop('session_holds');

    expect($device->refresh()->revoked_at)->toBeNull()
        ->and($device->browser_hash)->toBe(hash('sha256', 'browser'))
        ->and($device->credential_hash)->toBe(hash('sha256', 'first'))
        ->and(DB::table('terminal_employee_sessions')->sole())->toEqual($session);
    expect($confirm()['status'])->toBe('revoked');
    $this->assertDatabaseEmpty('terminal_employee_sessions');
});

it('ends at exactly two idle minutes, even with polling, and never reuses a previous selection', function () {
    $stale = ($this->screen)()['names'][0]['selection'];
    expect(($this->unlock)())->toBeTrue();
    $actor = ($this->screen)()['actor'];
    expect($actor['remaining'])->toBe(120000);
    $this->time = $this->time->addSeconds(119);
    expect(($this->screen)()['actor']['remaining'])->toBe(1000);
    $this->time = $this->time->addSecond();
    expect(($this->screen)('first', $actor['screen'])['actor'])->toBeNull()
        ->and($this->sessions->unlock($this->team, 'first', $stale, '047293'))->toBeFalse()
        ->and(($this->unlock)())->toBeTrue();
});

it('caps visible activity at twelve hours from verification even when the idle deadline is later', function () {
    ($this->unlock)();
    $screen = ($this->screen)()['actor']['screen'];
    $this->time = $this->time->addSeconds(91);
    expect(($this->screen)('first', $screen)['actor']['remaining'])->toBe(120000);
    $this->time = $this->time->subSeconds(91)->addHours(12)->subSecond();
    DB::table('terminal_employee_sessions')->update(['idle_expires_at' => $this->time->addMinute()]);
    expect(($this->screen)('first', $screen)['actor']['remaining'])->toBe(1000);
    $this->time = $this->time->addSecond();
    expect(($this->screen)('first', $screen)['actor'])->toBeNull();
});

it('ends employee sessions at every branch of the withdrawn restaurant and nowhere else', function () {
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $other = app(CreateTeam::class)->handle($this->user, 'Other');
    $elsewhere = $other->branches()->sole();
    $elsewhere->update(['is_active' => true]);
    $this->pins->replace($other->memberships()->sole(), '829305');
    foreach (['south' => $south, 'other' => $elsewhere] as $key => $branch) {
        ServiceTerminal::forceCreate(['branch_id' => $branch->id, 'name' => $key, 'authorized_at' => $this->time, 'credential_hash' => hash('sha256', $key)]);
    }
    $selection = $this->sessions->screen($other, 'other')['names'][0]['selection'];
    expect($this->sessions->unlock($other, 'other', $selection, '829305'))->toBeTrue();
    $unaffected = DB::table('terminal_employee_sessions')->sole();
    expect(($this->unlock)())->toBeTrue()->and(($this->unlock)('south', 'Sonia', '731905'))->toBeTrue();
    $devices = DB::table('service_terminals')->orderBy('id')->get();
    DB::table('service_pin_retries')->insert(['membership_id' => $this->member->id, 'failures' => 5, 'paused_until' => $this->time->addMinutes(5)]);
    $pause = DB::table('service_pin_retries')->sole();

    $this->team->update(['withdrawn_at' => $this->time]);

    expect(DB::table('terminal_employee_sessions')->sole())->toEqual($unaffected)
        ->and(fn () => ($this->screen)('first'))->toThrow(HttpException::class)
        ->and(fn () => ($this->screen)('south'))->toThrow(HttpException::class)
        ->and($this->sessions->screen($other, 'other')['actor']['name'])->toBe('Luis')
        ->and(DB::table('service_terminals')->orderBy('id')->get())->toEqual($devices)
        ->and(DB::table('service_pin_retries')->sole())->toEqual($pause);
});

it('rejects a previous employee selection even when the terminal missed the entire restaurant withdrawal', function () {
    $selection = array_column(($this->screen)()['names'], 'selection', 'name')['Luis'];
    $restaurant = DB::table('teams')->where('id', $this->team->id);
    $restaurant->update(['withdrawn_at' => $this->time]);
    $restaurant->update(['withdrawn_at' => null]);

    expect($this->sessions->unlock($this->team, 'first', $selection, '047293'))->toBeFalse();
    $this->assertDatabaseEmpty('service_pin_retries');
    expect(($this->unlock)())->toBeTrue();
});

it('ends only the employee’s personal and terminal Service sessions after :dataset', function (bool $reset) {
    $service = app(PersonalServiceSessions::class);
    $employee = $service->authenticateWithPassword($this->user->email, 'password');
    $coworker = $service->authenticateWithPassword($this->owner->email, 'password');
    expect(($this->unlock)())->toBeTrue()->and(($this->unlock)('second', 'Sonia', '731905'))->toBeTrue();
    $devices = DB::table('service_terminals')->orderBy('id')->get();
    DB::table('service_pin_retries')->insert(['membership_id' => $this->member->id, 'failures' => 5, 'paused_until' => $this->time->addMinutes(5)]);
    $pause = DB::table('service_pin_retries')->sole();
    $password = ['password' => 'new-password', 'password_confirmation' => 'new-password'];

    if ($reset) {
        $this->post(route('password.update'), $password + [
            'email' => $this->user->email, 'token' => Password::createToken($this->user),
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('login');
    } else {
        $this->actingAs($this->user)->put(route('user-password.update'), $password + ['current_password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('login');
    }

    expect(fn () => $service->authenticatedUser($employee))->toThrow(AuthorizationException::class)
        ->and($service->authenticatedUser($coworker)->is($this->owner))->toBeTrue()
        ->and(($this->screen)()['actor'])->toBeNull()
        ->and(($this->screen)('second')['actor']['name'])->toBe('Sonia')
        ->and(DB::table('service_terminals')->orderBy('id')->get())->toEqual($devices)
        ->and(DB::table('service_pin_retries')->sole())->toEqual($pause)
        ->and(($this->unlock)())->toBeFalse();

    $this->time = $this->time->addMinutes(5);
    expect(($this->unlock)())->toBe(! $reset);
})->with(['an authenticated password change' => false, 'a completed password reset' => true]);

it('requires fresh entry even if access returns before the next request after :dataset', function (string $event) {
    expect(($this->unlock)())->toBeTrue();
    match ($event) {
        'a branch suspension' => [DB::table('branches')->update(['is_active' => false]), DB::table('branches')->update(['is_active' => true])],
        'restaurant withdrawal' => [$this->team->update(['withdrawn_at' => $this->time]), $this->team->update(['withdrawn_at' => null])],
        'employment deactivation' => [$this->member->update(['status' => EmploymentStatus::Inactive]), $this->member->update(['status' => EmploymentStatus::Active])],
        'Service removal' => [$this->roles->remove($this->team, $this->owner, $this->user, $this->role), ($this->assign)()],
        'PIN replacement' => $this->pins->replace($this->member, '834092'),
        'missing PIN state' => DB::table('service_pins')->where('membership_id', $this->member->id)->delete(),
    };
    expect(($this->screen)()['actor'])->toBeNull()->and(($this->unlock)('first', 'Sonia', '731905'))->toBeTrue();
})->with(['a branch suspension', 'restaurant withdrawal', 'employment deactivation', 'Service removal', 'PIN replacement', 'missing PIN state']);
