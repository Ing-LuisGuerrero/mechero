<?php

use App\Actions\Teams\CreateTeam;
use App\Data\OrderInput;
use App\Data\RoleDefinition;
use App\Data\Seating;
use App\Enums\AccessPermission;
use App\Enums\BillCancellationReason;
use App\Enums\EmploymentStatus;
use App\Enums\OrderAction;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\ServiceTerminal;
use App\Models\Team;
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
    $this->postJson($url, ['table' => $table->id, 'visit' => $visit, 'previous' => 2, 'guests' => 4])->assertJsonPath('result', 'updated');
    $this->time = $this->time->addMinute();
    $this->postJson($url, ['table' => $table->id, 'visit' => $visit, 'previous' => 4, 'guests' => 3])->assertJsonPath('result', 'updated');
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
    $this->postJson($url, $edit)->assertJsonPath('actor.result', 'updated');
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
    $this->postJson("https://localhost/service/{$this->team->slug}/branches/{$south->id}/bills", $edit)->assertJsonPath('result', 'stale');
    foreach (['previous' => null, 'visit' => null, 'guests' => 2, 'seatingVersion' => 0] as $field => $invalid) {
        $this->postJson("$url/bills", [$field => $invalid] + $edit)->assertUnprocessable();
    }
    $this->postJson("$url/bills", ['visit' => $bill['id'] + 1] + $edit)->assertJsonPath('result', 'stale');
    $this->postJson("$url/bills", $edit, ['X-Service-Session' => 'old'])->assertConflict();
    $this->time = $this->time->addSeconds(30);
    $this->postJson("$url/bills", $edit)->assertJsonPath('result', 'updated')->assertJsonPath('tables.0.visit.guests', 4);
    $this->postJson("$url/bills", ['guests' => 8] + $edit)->assertJsonPath('result', 'stale');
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
    $this->postJson($terminal, $input)->assertJsonPath('actor.result', 'updated')->assertJsonPath('actor.tables.0.visit.guests', 5);
    $input = ['previous' => 5, 'guests' => 6] + $input;
    $this->sessions->lock($this->team, 'first', $screen);
    ($this->unlock)('first', 'Sonia', '731905');
    $this->postJson($terminal, $input)->assertConflict();
    $owner = ($this->screen)()['actor'];
    $this->postJson($terminal, ['screen' => $owner['screen']] + $input)->assertJsonPath('actor.result', 'stale')->assertJsonMissingPath('actor.tables.0.visit.editableId');
    DB::table('bills')->update(['waiter_id' => $this->team->memberships()->where('user_id', $this->owner->id)->sole()->id]);
    $this->sessions->lock($this->team, 'first', $owner['screen']);
    ($this->unlock)();
    $this->postJson($terminal, ['screen' => ($this->screen)()['actor']['screen']] + $input)->assertJsonPath('actor.result', 'stale');
    $this->assertDatabaseCount('guest_count_changes', 2)->assertDatabaseHas('bills', ['guest_count' => 5]);
});

describe('guest count approval', function () {
    beforeEach(function () {
        $this->branch->forceFill(['table_service' => true])->save();
        $table = $this->branch->tables()->create(['name' => 'Window']);
        $table->forceFill(['applied_at' => now(), 'is_active' => true, 'capacity' => 3])->save();
        $this->grant = function (User $employee, string $name, array $grants, ?Team $restaurant = null) {
            $restaurant ??= $this->team;
            $definition = new RoleDefinition($restaurant->id, $name, RoleTemplate::CustomService, $grants);
            $role = $this->roles->create($restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
            $this->roles->assign($restaurant, $this->owner, $employee, $role);

            return $role;
        };
        $this->all = ['scope' => 'all_branches', 'branches' => []];
        $this->tableRole = ($this->grant)($this->user, 'Tables', array_fill_keys(['floor:view', 'bills:open', 'bills:approve-guest-updates'], $this->all));
        $this->editRole = ($this->grant)($this->user, 'Waiter', ['bills:update-guests' => ['level' => 'requires_approval'] + $this->all]);
        $this->ownerMember = $this->team->memberships()->where('user_id', $this->owner->id)->sole();
        $this->personal = app(PersonalServiceSessions::class);
        $this->credential = $this->personal->authenticateWithPassword($this->user->email, 'password');
        $this->url = "https://localhost/service/{$this->team->slug}/branches/{$this->branch->id}";
        $this->withCredentials()->withCookie('__Host-mechero_personal_service', $this->credential);
        $session = $this->get($this->url)->assertOk()->inertiaProps('session');
        $this->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => csrf_token(), 'X-Service-Session' => $session]);
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->postJson("$this->url/bills", ['table' => $table->id, 'guests' => 2, 'seatingVersion' => 0])->assertOk()->assertJsonPath('opened', true);
        $this->bill = (array) DB::table('bills')->sole();
        $this->edit = ['table' => $table->id, 'visit' => $this->bill['id'], 'previous' => 2, 'guests' => 4];
        $this->propose = fn () => $this->postJson("$this->url/bills", $this->edit)->assertOk()->assertJsonPath('result', 'approval_required')
            ->assertJsonPath('tables', fn ($tables) => collect($tables)->firstWhere('id', $table->id)['visit']['guests'] === 2)
            ->assertJsonPath('approval.remaining', 120000)->json('approval');
        $this->confirm = fn (array $review, string $pin = '731905') => [
            'approval' => $review['id'], 'action' => 'confirm', 'selection' => $review['candidates'][0]['selection'], 'service_pin' => $pin,
        ];
        $this->addApprover = function () {
            $this->lead = User::factory()->create(['name' => 'Zoe']);
            $this->leadMember = $this->team->memberships()->create(['user_id' => $this->lead->id]);
            $this->pins->replace($this->leadMember, '731905');
            $this->roles->assign($this->team, $this->owner, $this->lead, $this->role);
            $this->approveRole = ($this->grant)($this->lead, 'Approve only', ['bills:approve-guest-updates' => $this->all]);
        };
    });

    it('distinguishes eligible employees with the same name and PIN by their employee number', function () {
        ($this->addApprover)();
        $this->lead->update(['name' => $this->owner->name]);
        $review = ($this->propose)();
        $choices = collect($review['candidates'])->keyBy('employeeNumber');
        expect($choices->keys()->all())->toEqualCanonicalizing([$this->ownerMember->id, $this->leadMember->id]);

        $selection = $choices[$this->leadMember->id]['selection'];
        $this->postJson("$this->url/approvals", compact('selection') + ($this->confirm)($review))->assertJsonPath('result', 'updated');
        $this->assertDatabaseHas('service_approvals', ['id' => $review['id'], 'approved_by' => $this->leadMember->id]);
    });

    it('checks the selected approval-only employee even with identical PINs and commits the exact personal edit once', function () {
        ($this->addApprover)();
        $other = User::factory()->create();
        $this->pins->replace($this->team->memberships()->create(['user_id' => $other->id]), '731905');
        $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
        $south->forceFill(['table_service' => true])->save();
        ($this->grant)($other, 'South only', ['service:access' => $this->all, 'bills:update-guests' => $this->all,
            'bills:approve-guest-updates' => ['scope' => 'named_branches', 'branches' => [$south->id]]]);
        $review = ($this->propose)();
        expect($review)->toMatchArray($this->edit + ['requester' => 'Luis', 'tableName' => 'Window', 'branch' => 'North'])
            ->and(array_column($review['candidates'], 'name'))->toBe(['Sonia', 'Zoe'])
            ->and(array_column($review['candidates'], 'employeeNumber'))->toBeEmpty();
        $this->assertDatabaseEmpty('guest_count_changes');
        $confirm = ['selection' => $review['candidates'][1]['selection']] + ($this->confirm)($review);
        $url = "$this->url/approvals";
        $this->postJson($url, $confirm + ['guests' => 7])->assertUnprocessable();
        $this->postJson($url, ['service_pin' => ' 731905'] + $confirm)->assertUnprocessable();
        $this->postJson($url, $confirm, ['X-Service-Session' => 'previous'])->assertConflict();
        $this->postJson("https://localhost/service/{$this->team->slug}/branches/$south->id/approvals", $confirm)->assertJsonPath('result', 'stale');
        $this->postJson($url, ['selection' => str_repeat('x', 64)] + $confirm)->assertJsonPath('result', 'denied');
        $this->assertDatabaseEmpty('service_pin_retries');
        $this->time = $this->time->addSeconds(37);
        $this->postJson($url, ['service_pin' => '047293'] + $confirm)->assertJsonPath('result', 'denied')->assertJsonPath('approval.remaining', 83000);
        $this->assertDatabaseHas('service_pin_retries', ['membership_id' => $this->leadMember->id, 'failures' => 1]);
        $this->postJson($url, $confirm)->assertJsonPath('result', 'updated')->assertJsonPath('tables.0.visit.guests', 4)
            ->assertJsonPath('tables.0.seatingVersion', 2)->assertJsonPath('approval', null)->assertJsonMissingPath('tables.0.visit.historyId');
        $this->postJson($url, $confirm)->assertJsonPath('result', 'stale')->assertJsonPath('tables.0.seatingVersion', 2);
        $this->assertDatabaseEmpty('service_pin_retries')->assertDatabaseEmpty('terminal_employee_sessions');
        expect((array) DB::table('bills')->sole())->toBe(array_replace($this->bill, ['guest_count' => 4]))
            ->and($this->personal->authenticatedUser($this->credential)->id)->toBe($this->user->id);
        $change = DB::table('guest_count_changes')->sole();
        expect((array) $change)->toMatchArray(['changed_by' => $this->member->id, 'bill_id' => $this->bill['id'], 'previous_count' => 2, 'new_count' => 4]);
        expect((array) DB::table('service_approvals')->sole())->toMatchArray([
            'id' => $review['id'], 'guest_count_change_id' => $change->id, 'requested_by' => $this->member->id,
            'approved_by' => $this->leadMember->id, 'approved_at' => $change->changed_at, 'pending_session' => null,
        ]);
        ($this->grant)($this->user, 'History', ['bills:view-own-history' => $this->all]);
        $this->getJson("$this->url/bills/$change->bill_id/history")->assertOk()->assertJsonPath('opening.guests', 2)
            ->assertJsonCount(1, 'changes')->assertJsonPath('changes.0.employee', 'Luis')->assertJsonPath('changes.0.from', 2)->assertJsonPath('changes.0.to', 4);
        $next = $this->postJson("$this->url/bills", ['previous' => 4, 'guests' => 5] + $this->edit)
            ->assertJsonPath('approval.candidates.0.name', 'Zoe')->json('approval');
        $this->postJson($url, ['approval' => $next['id']] + $confirm)->assertJsonPath('result', 'denied');
        $this->assertDatabaseEmpty('service_pin_retries');
        $this->time = $this->time->addMinutes(2);
        $this->artisan('employees:prune')->assertSuccessful();
        DB::table('bills')->where('id', $change->bill_id)->update(['waiter_id' => $this->ownerMember->id]);
        expect(DB::table('guest_count_changes')->sole()->changed_by)->toBe($this->member->id)
            ->and((array) DB::table('service_approvals')->sole())->toMatchArray([
                'id' => $review['id'], 'requested_by' => $this->member->id, 'approved_by' => $this->leadMember->id,
            ]);
    });

    it('keeps a single original deadline through retry, a competing save and unrelated work, then requires fresh review', function () {
        $this->postJson("$this->url/bills", ['previous' => 3] + $this->edit)->assertJsonPath('result', 'stale')->assertJsonPath('approval', null);
        $review = ($this->propose)();
        $this->time = $this->time->addSeconds(65);
        $this->getJson("$this->url/bills")->assertJsonMissingPath('result')->assertJsonPath('approval.id', $review['id']);
        $this->postJson("$this->url/bills", ['guests' => 7] + $this->edit)->assertJsonPath('result', 'pending')
            ->assertJsonPath('approval.id', $review['id'])->assertJsonPath('approval.guests', 4);
        $table = $this->branch->tables()->create(['name' => 'Garden']);
        $table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
        $this->postJson("$this->url/bills", ['table' => $table->id, 'guests' => 3, 'seatingVersion' => 0])->assertJsonPath('opened', true)->assertJsonPath('approval.remaining', 55000);
        $url = "$this->url/approvals";
        $this->time = $this->time->addSeconds(54);
        $this->postJson($url, ['action' => 'retry', 'approval' => $review['id']])->assertJsonPath('result', 'approval_required')->assertJsonPath('approval.remaining', 1000);
        $this->time = $this->time->addSecond();
        $this->postJson($url, ($this->confirm)($review))->assertJsonPath('result', 'stale')->assertJsonPath('approval', null);
        $next = ($this->propose)();
        $this->postJson($url, ['action' => 'dismiss', 'approval' => $next['id']])->assertJsonPath('result', 'dismissed')->assertJsonPath('approval', null);
        $this->postJson($url, ($this->confirm)($next))->assertJsonPath('result', 'stale');
        $this->assertDatabaseEmpty('service_approvals')->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_pin_retries');
    });

    it('keeps the original North review and selected employee when :dataset', function (string $employee, string $permission, bool $south) {
        ($this->addApprover)();
        $branch = $south ? $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]) : $this->branch;
        $review = ($this->propose)();
        $selection = $review['candidates'][1]['selection'];
        $this->time = $this->time->addSeconds(17);
        $role = ($this->grant)($this->$employee, 'Extra duties', [
            $permission => ['scope' => 'named_branches', 'branches' => [$branch->id]],
        ]);

        $this->getJson("$this->url/bills")->assertJsonPath('approval.id', $review['id'])
            ->assertJsonPath('approval.remaining', 103000)->assertJsonPath('approval.candidates.1.selection', $selection);
        $this->roles->remove($this->team, $this->owner, $this->$employee, $role);
        $this->postJson("$this->url/approvals", compact('selection') + ($this->confirm)($review))
            ->assertJsonPath('result', 'updated')->assertJsonPath('tables.0.visit.guests', 4);
        $this->roles->remove($this->team, $this->owner, $this->user, $this->editRole);
        $this->assertDatabaseCount('guest_count_changes', 1)->assertDatabaseHas('service_approvals', [
            'id' => $review['id'], 'approved_by' => $this->leadMember->id,
        ]);
    })->with([
        'the waiter can take orders in South' => ['user', 'orders:take', true],
        'the waiter can edit directly in South' => ['user', 'bills:update-guests', true],
        'another role also lets the waiter see the North floor' => ['user', 'floor:view', false],
        'the approver gains approval rights in South' => ['lead', 'bills:approve-guest-updates', true],
        'another role also lets the approver approve in North' => ['lead', 'bills:approve-guest-updates', false],
        'the approver can edit their own counts in North' => ['lead', 'bills:update-guests', false],
    ]);

    it('keeps one valid request per personal session until :dataset', function (bool $otherRestaurant, string $change) {
        $restaurant = $this->team;
        if ($otherRestaurant) {
            $restaurant = app(CreateTeam::class)->handle($this->owner, 'Casa Sur');
            $this->pins->replace($restaurant->memberships()->sole(), '731905');
            $restaurant->memberships()->create(['user_id' => $this->user->id]);
        }
        $south = $restaurant->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
        $south->forceFill(['table_service' => true])->save();
        $table = $south->tables()->create(['name' => 'Patio']);
        $table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
        $scope = ['scope' => 'named_branches', 'branches' => [$south->id]];
        ($this->grant)($this->user, 'South edits', [
            'service:access' => $scope, 'floor:view' => $scope, 'bills:open' => $scope,
            'bills:update-guests' => ['level' => 'requires_approval'] + $scope,
        ], $restaurant);
        $url = "https://localhost/service/$restaurant->slug/branches/$south->id";
        $visit = $this->postJson("$url/bills", ['table' => $table->id, 'guests' => 3, 'seatingVersion' => 0])->assertJsonPath('opened', true)->json('tables.0.visit.editableId');
        $edit = ['table' => $table->id, 'visit' => $visit, 'previous' => 3, 'guests' => 5];
        $north = ($this->propose)();
        $this->time = $this->time->addSeconds(23);
        $this->postJson("$url/bills", $edit)->assertJsonPath('result', 'pending')->assertJsonPath('approval', null)
            ->assertDontSee($north['id'])->assertDontSee('Window');
        $this->getJson("$this->url/bills")->assertJsonPath('approval.id', $north['id'])->assertJsonPath('approval.remaining', 97000);

        match ($change) {
            'permission' => $this->roles->remove($this->team, $this->owner, $this->user, $this->editRole),
            'visit' => DB::table('bills')->where('id', $this->bill['id'])->update(['visit_ended_at' => $this->time]),
            'employment' => $this->member->update(['status' => EmploymentStatus::Inactive]),
        };
        $review = $this->postJson("$url/bills", $edit)->assertJsonPath('result', 'approval_required')
            ->assertJsonPath('approval.visit', $visit)->assertJsonPath('approval.remaining', 120000)->json('approval');
        $this->assertDatabaseMissing('service_approvals', ['id' => $north['id']]);
        $this->postJson("$url/approvals", ($this->confirm)($review))->assertJsonPath('result', 'updated');
        $this->assertDatabaseHas('bills', ['id' => $this->bill['id'], 'guest_count' => 2])
            ->assertDatabaseHas('bills', ['id' => $visit, 'guest_count' => 5])->assertDatabaseCount('guest_count_changes', 1);
    })->with([
        'the original branch loses edit access' => [false, 'permission'],
        'the original visit ends' => [false, 'visit'],
        'the other restaurant revokes edit access' => [true, 'permission'],
        'the other restaurant ends the original visit' => [true, 'visit'],
        'the other restaurant deactivates the waiter' => [true, 'employment'],
    ]);

    it('invalidates a reviewed edit without checking the PIN after :dataset', function (string $change) {
        $review = ($this->propose)();
        $bill = DB::table('bills')->where('id', $this->bill['id']);
        match ($change) {
            'another edit' => $bill->update(['guest_count' => 3]),
            'reassignment' => $bill->update(['waiter_id' => $this->ownerMember->id]),
            'payment request' => $bill->update(['awaiting_payment' => true]),
            'payment request and resume' => $bill->update(['checkout_version' => 2]),
            'a table rename' => DB::table('dining_tables')->where('id', $this->edit['table'])->update(['name' => 'Door']),
            'branch suspension and reopening' => [
                $this->branch->update(['is_active' => false]),
                $this->branch->update(['is_active' => true]),
            ],
            'removal and restoration of the role' => [
                $this->roles->remove($this->team, $this->owner, $this->user, $this->editRole),
                $this->roles->assign($this->team, $this->owner, $this->user, $this->editRole),
            ],
            'removal and restoration of floor access' => [
                $this->roles->remove($this->team, $this->owner, $this->user, $this->tableRole),
                $this->roles->assign($this->team, $this->owner, $this->user, $this->tableRole),
            ],
            'temporary direct edit access' => $this->roles->remove($this->team, $this->owner, $this->user,
                ($this->grant)($this->user, 'Direct', ['bills:update-guests' => $this->all])),
        };
        $before = DB::table('bills')->orderBy('id')->get();
        $this->postJson("$this->url/approvals", ($this->confirm)($review))->assertJsonPath('result', 'stale')->assertJsonPath('approval', null);
        expect(DB::table('bills')->orderBy('id')->get())->toEqual($before);
        $this->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_approvals');
    })->with(['another edit', 'reassignment', 'payment request', 'payment request and resume', 'a table rename', 'branch suspension and reopening', 'removal and restoration of the role', 'removal and restoration of floor access', 'temporary direct edit access']);

    it('rejects the old approval after the owner cancels and the same waiter seats another party of two', function () {
        ($this->grant)($this->user, 'History', ['bills:view-own-history' => $this->all]);
        $review = ($this->propose)();
        $visit = $review['visit'];
        ($this->unlock)('first', 'Sonia', '731905');
        $screen = ($this->screen)()['actor']['screen'];
        $submit = fn (OrderInput $order) => $this->sessions->screen($this->team, 'first', $screen, order: $order)['actor'];
        $cancel = $submit(new OrderInput($visit, OrderAction::View))['orders']['cancellationReview'];
        $floor = $submit(new OrderInput($visit, OrderAction::Cancel, review: $cancel, reason: BillCancellationReason::DuplicateSeating));
        expect($floor['orders']['cancelled'])->toBeTrue();

        ($this->unlock)('second');
        $screen = ($this->screen)('second')['actor']['screen'];
        $party = new Seating($review['table'], 2, seatingVersion: $floor['tables'][0]['seatingVersion']);
        $next = $this->sessions->screen($this->team, 'second', $screen, $party)['actor']['tables'][0]['visit']['historyId'];
        expect($next)->not->toBe($visit);
        $this->postJson("$this->url/approvals", ($this->confirm)($review))->assertJsonPath('result', 'stale')->assertJsonPath('approval', null)
            ->assertJsonPath('tables.0.visit.editableId', $next)->assertJsonPath('tables.0.visit.guests', 2);
        $this->getJson("$this->url/bills/$visit/history")->assertForbidden();
        $this->getJson("$this->url/bills/$next/history")->assertOk()->assertJsonPath('opening.guests', 2)->assertJsonPath('changes', []);
        $this->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_approvals')->assertDatabaseEmpty('service_pin_retries');
    });

    it('requires a fresh selection after the approver regains :dataset with the same PIN', function (string $access) {
        ($this->addApprover)();
        $review = ($this->propose)();
        $confirm = ['selection' => $review['candidates'][1]['selection']] + ($this->confirm)($review);
        if ($access === 'employment') {
            $this->leadMember->update(['status' => EmploymentStatus::Inactive]);
            $this->leadMember->update(['status' => EmploymentStatus::Active]);
        } else {
            $this->roles->remove($this->team, $this->owner, $this->lead, $this->role);
            $this->roles->assign($this->team, $this->owner, $this->lead, $this->role);
        }
        $url = "$this->url/approvals";
        $fresh = $this->postJson($url, $confirm)->assertJsonPath('result', 'denied')->json('approval');
        $this->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_pin_retries');
        $this->postJson($url, ['selection' => $fresh['candidates'][1]['selection']] + $confirm)->assertJsonPath('result', 'updated');
        $this->assertDatabaseHas('service_approvals', ['approved_by' => $this->leadMember->id]);
    })->with(['employment', 'Service entry']);

    it('rejects a different personal login for the same waiter and discards the request at sign-out', function () {
        $review = ($this->propose)();
        $other = $this->personal->authenticateWithPassword($this->user->email, 'password');
        $this->withCookie('__Host-mechero_personal_service', $other);
        $session = $this->get($this->url)->assertOk()->inertiaProps('session');
        $this->withHeader('X-Service-Session', $session);
        $this->postJson("$this->url/approvals", ($this->confirm)($review))->assertJsonPath('result', 'stale')->assertJsonPath('approval', null);
        $this->personal->end($this->credential);
        $this->assertDatabaseEmpty('service_approvals')->assertDatabaseEmpty('service_pin_retries')->assertDatabaseEmpty('guest_count_changes');
    });

    it('drops an ineligible selection, keeps alternatives and never turns approval into direct execution', function () {
        ($this->addApprover)();
        $review = ($this->propose)();
        $confirm = ['selection' => $review['candidates'][1]['selection']] + ($this->confirm)($review);
        $this->roles->remove($this->team, $this->owner, $this->lead, $this->approveRole);
        $url = "$this->url/approvals";
        $this->postJson($url, $confirm)->assertJsonPath('result', 'denied')->assertJsonCount(1, 'approval.candidates')
            ->assertJsonPath('approval.candidates.0.name', 'Sonia')->assertDontSee('Zoe');
        $this->roles->assign($this->team, $this->owner, $this->lead, $this->approveRole);
        $this->postJson($url, $confirm)->assertJsonPath('result', 'denied');
        $this->pins->replace($this->ownerMember, '047293');
        $this->postJson($url, ($this->confirm)($review, '047293'))->assertJsonPath('result', 'denied');
        $this->roles->remove($this->team, $this->owner, $this->user, $this->editRole);
        $this->postJson($url, $confirm)->assertForbidden();
        $this->postJson("$this->url/bills", $this->edit)->assertForbidden();
        ($this->grant)($this->user, 'Direct', ['bills:update-guests' => $this->all]);
        $this->postJson($url, $confirm)->assertForbidden();
        $this->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('service_pin_retries');
        $this->postJson("$this->url/bills", $this->edit)->assertJsonPath('result', 'updated');
    });

    it('reports missing authority, setup or a shared pause without naming the blocked employee or automatically applying', function () {
        $this->ownerMember->update(['status' => EmploymentStatus::Inactive]);
        $review = ($this->propose)();
        expect($review['candidates'])->toBe([])->and($review['unavailable'])->toBe('authority');
        $this->ownerMember->update(['status' => EmploymentStatus::Active]);
        DB::table('service_pins')->where('membership_id', $this->ownerMember->id)->update(['invalidated' => true]);
        $url = "$this->url/approvals";
        $retry = ['action' => 'retry', 'approval' => $review['id']];
        $this->postJson($url, $retry)->assertJsonPath('approval.unavailable', 'pin')->assertDontSee('Sonia');
        $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
        ServiceTerminal::where('name', 'second')->update(['branch_id' => $south->id]);
        expect(($this->unlock)('second', 'Sonia', '731905'))->toBeFalse();
        $this->assertDatabaseEmpty('service_pin_retries');
        $this->pins->replace($this->ownerMember, '052584');
        $review = $this->postJson($url, $retry)->assertJsonCount(1, 'approval.candidates')->json('approval');
        for ($i = 0; $i < 3; $i++) {
            expect(($this->unlock)('second', 'Sonia', '987654'))->toBeFalse();
        }
        $this->postJson($url, ($this->confirm)($review))->assertJsonPath('result', 'denied');
        $this->postJson($url, ($this->confirm)($review))->assertJsonPath('approval.unavailable', 'paused')
            ->assertJsonPath('approval.retryAfter', 300)->assertJsonCount(0, 'approval.candidates')->assertDontSee('Sonia');
        $pause = DB::table('service_pin_retries')->sole();
        expect($pause->membership_id)->toBe($this->ownerMember->id)->and($pause->failures)->toBe(5);
        $this->time = $this->time->addMinute();
        $this->postJson($url, ($this->confirm)($review, '052584'))->assertJsonPath('approval.retryAfter', 240);
        expect(($this->unlock)('second', 'Sonia', '052584'))->toBeFalse()->and(DB::table('service_pin_retries')->sole())->toEqual($pause);
        $this->time = $this->time->addMinutes(4);
        $this->postJson($url, $retry)->assertJsonPath('result', 'stale');
        $this->assertDatabaseEmpty('guest_count_changes');
        $fresh = ($this->propose)();
        $this->postJson($url, ($this->confirm)($fresh, '052584'))->assertJsonPath('result', 'updated');
        $this->assertDatabaseEmpty('service_pin_retries');
    });

    it('binds the confirmation to the original unlocked screen and limits attempts across employee selections', function () {
        ($this->addApprover)();
        $personal = ($this->propose)();
        expect(($this->unlock)())->toBeTrue();
        $screen = ($this->screen)()['actor']['screen'];
        $browser = bin2hex(random_bytes(32));
        ServiceTerminal::where('name', 'first')->update(['browser_hash' => hash('sha256', $browser), 'generation' => 'original']);
        $this->withCookies(['__Host-mechero_terminal_mode' => $browser, '__Host-mechero_device_original' => 'first']);
        $url = 'https://localhost/terminal';
        $review = $this->postJson("$url/bills", compact('screen') + $this->edit)->assertJsonPath('actor.name', 'Luis')
            ->assertJsonPath('actor.result', 'approval_required')->json('actor.approval');
        $this->postJson("$url/approvals", compact('screen') + ($this->confirm)($personal))->assertJsonPath('actor.result', 'stale')
            ->assertJsonPath('actor.approval.id', $review['id']);
        $confirm = compact('screen') + ($this->confirm)($review);
        $this->postJson("$url/lock", compact('screen'))->assertNoContent();
        expect(($this->unlock)('first', 'Zoe', '731905'))->toBeTrue();
        $this->postJson("$url/approvals", $confirm)->assertConflict();
        $this->sessions->lock($this->team, 'first', ($this->screen)()['actor']['screen']);
        expect(($this->unlock)())->toBeTrue();
        $screen = ($this->screen)()['actor']['screen'];
        $this->postJson("$url/approvals", compact('screen') + $confirm)->assertJsonPath('actor.result', 'stale');
        $review = $this->postJson("$url/bills", compact('screen') + $this->edit)->json('actor.approval');
        $confirm = compact('screen') + ($this->confirm)($review);
        config(['terminal' => ['source' => 5, 'profile' => 1, 'pairing' => 5, 'screen' => 5, 'unlock' => 5]]);
        $this->postJson("$url/approvals", ['service_pin' => '047293'] + $confirm)->assertJsonPath('actor.result', 'denied');
        $this->postJson("$url/approvals", ['selection' => $review['candidates'][1]['selection']] + $confirm)->assertTooManyRequests();
        $this->assertDatabaseCount('service_pin_retries', 1)->assertDatabaseEmpty('guest_count_changes');
        $this->time = $this->time->addSecond();
        $this->postJson("$url/approvals", $confirm)->assertJsonPath('actor.result', 'updated')->assertJsonPath('actor.name', 'Luis')
            ->assertJsonPath('actor.screen', $screen)->assertJsonPath('actor.tables.0.visit.guests', 4);
        expect(DB::table('terminal_employee_sessions')->sole()->membership_id)->toBe($this->member->id);
        $this->assertDatabaseEmpty('service_pin_retries')->assertDatabaseCount('guest_count_changes', 1);
    });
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
