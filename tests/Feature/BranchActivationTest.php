<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\BranchState;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Branch;
use App\Models\DashboardSession;
use App\Models\PersonalServiceSession;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\BranchAvailability;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\ManageServicePin;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use App\Services\ServicePinStore;
use App\Services\TerminalSessions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Parrilla', 'parrilla', 'centro');
    $this->restaurant->forceFill(['country' => 'MX', 'currency' => 'MXN'])->save();
    $this->profile = ['location' => ['city' => 'Monterrey', 'address' => 'Stall 12'], 'time_zone' => 'America/Monterrey',
        'weekly_hours' => array_fill_keys(Branch::WEEKDAYS, ['mode' => 'all_day', 'periods' => []])];
    $this->branch = $this->restaurant->branches()->sole();
    $this->branch->forceFill($this->profile)->save();
    $this->product = $this->restaurant->products()->create(['name' => 'Water', 'price' => '0', 'currency' => 'MXN',
        'category_id' => $this->restaurant->categories()->create(['name' => 'Drinks'])->id]);
    $this->product->publish($this->product->draftRevision());
    $this->product->refresh();
    $this->item = '/parrilla/products/'.$this->product->id;
    $this->index = '/parrilla/establishment';
    $this->url = "$this->index/branches/centro";
    $this->dashboardAs($this->owner, $this->restaurant)->from($this->index);
    $this->review = fn () => ['revision' => $this->get($this->index)->assertOk()->inertiaProps('revision')];
    $this->readiness = fn () => $this->get($this->index)->assertOk()->inertiaProps('branches.0');
    $this->confirm = fn () => ['revision' => ($this->readiness)()['activationRevision'], 'confirmed' => true];
    $this->suspension = fn () => ['revision' => ($this->readiness)()['suspensionRevision'], 'confirmed' => true];
    $this->prepareEmployee = function (User $employee, array $branchIds) {
        config(['auth.service_pin_keys' => base64_encode(random_bytes(32)), 'auth.guards.personal_service.allow_insecure_cookies' => true]);
        $member = $this->restaurant->memberships()->create(['user_id' => $employee->id]);
        $roles = app(RoleAdministration::class);
        $definition = new RoleDefinition($this->restaurant->id, 'Floor', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, $branchIds);
        $role = $roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($this->restaurant, $this->owner, $employee, $role);
        $pins = app(ManageServicePin::class);
        $review = $pins->review($this->restaurant, $employee, 'account');
        $pins->save($this->restaurant, $employee, 'account', $review['attempt'], $review['revision'], '047293', 'password', null, null);
        $this->withCookie('mechero_personal_service_local', app(PersonalServiceSessions::class)->authenticateWithPassword($employee->email, 'password'));

        return $member;
    };
});

it('applies the initial capacity with its table and requires separate confirmation to clear it before activation', function () {
    $this->branch->selectServiceModes(true, false);
    $tables = "$this->url/tables";
    $this->post("$tables/draft", ($this->review)() + ['name' => 'Stool', 'capacity' => '1'])->assertSessionHasNoErrors();
    $row = fn () => ($this->readiness)()['tables'][0];
    expect($row())->toMatchArray(['capacity' => null, 'draftCapacity' => ['people' => 1], 'appliedAt' => null]);
    $table = $row()['id'];
    $capacity = "$tables/$table/capacity";
    $review = fn () => ['revision' => $row()['revision']];
    $this->put($capacity, $review() + ['capacity' => 4])->assertForbidden();
    $this->post("$tables/draft", ($this->review)() + ['draft' => $table, 'name' => 'Counter'])->assertSessionHasNoErrors();
    $this->post("$tables/apply", ($this->review)() + ['draft' => $table, 'confirmed' => true])->assertSessionHasNoErrors();
    expect($row())->toMatchArray(['capacity' => 1, 'draftCapacity' => null, 'capacityChangedAt' => $row()['appliedAt']]);
    $this->put($capacity, $review() + ['capacity' => ''])->assertSessionHasNoErrors();
    expect($row())->toMatchArray(['capacity' => 1, 'draftCapacity' => ['people' => null]]);
    $this->post("$capacity/confirm", $review() + ['timing' => 'now'])->assertSessionHasErrors('confirmed');
    $this->post("$capacity/confirm", $review() + ['timing' => 'cutoff', 'confirmed' => true])->assertForbidden();
    $this->post("$capacity/confirm", $review() + ['timing' => 'now', 'confirmed' => true])->assertSessionHasNoErrors();
    expect($row())->toMatchArray(['capacity' => null, 'draftCapacity' => null, 'active' => true]);
    $this->put($capacity, $review() + ['capacity' => '99'])->assertSessionHasNoErrors();
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    expect(($this->readiness)()['state'])->toBe('active')
        ->and($row())->toMatchArray(['capacity' => null, 'draftCapacity' => ['people' => 99], 'queuedCapacity' => null]);
    $this->post("$capacity/confirm", $review() + ['timing' => 'now', 'confirmed' => true])->assertForbidden();
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('applies physical zones only on confirmation and leaves table moves in drafts at activation', function () {
    $this->branch->selectServiceModes(true, false);
    $table = $this->branch->applyInitialTable($this->branch->tables()->create(['name' => '4'])->id);
    $move = "$this->url/tables/$table->id/zone";
    $activation = ($this->confirm)();
    $this->post("$this->url/zones/draft", ($this->review)() + ['name' => ' Patio '])->assertSessionHasNoErrors();
    $zone = ($this->readiness)()['zones'][0];
    expect($zone)->toMatchArray(['name' => null, 'draft' => ['name' => 'Patio'], 'queued' => null]);
    $this->post("$this->url/activate", $activation)->assertSessionHasErrors('revision');
    $this->post("$move/draft", ($this->review)() + ['zone' => $zone['id']])->assertSessionHasErrors('zone');
    $confirm = "$this->url/zones/{$zone['id']}/confirm";
    $this->post($confirm, ($this->review)() + ['timing' => 'now'])->assertSessionHasErrors('confirmed');
    $this->post($confirm, ($this->review)() + ['confirmed' => true, 'timing' => 'cutoff'])->assertForbidden();
    $this->post($confirm, ($this->review)() + ['confirmed' => true, 'timing' => 'now'])->assertSessionHasNoErrors();
    $this->post("$move/draft", ($this->review)() + ['zone' => $zone['id']])->assertSessionHasNoErrors();
    $this->post("$move/confirm", ($this->review)() + ['confirmed' => true, 'timing' => 'cutoff'])->assertForbidden();
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    $after = ($this->readiness)();
    expect($after['state'])->toBe('active')->and($after['workAreas'])->toBe([])
        ->and($after['zones'][0]['name'])->toBe('Patio')->and($after['zones'][0]['appliedAt'])->toContain('America/Monterrey')
        ->and($after['tables'][0])->toMatchArray(['zoneId' => null, 'draftZone' => ['id' => $zone['id'], 'valid' => true]]);
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('applies only confirmed work areas before activation and keeps inactive areas and drafts optional', function () {
    $this->branch->forceFill(['takeaway' => true])->save();
    $areas = "$this->url/work-areas";
    $draft = ['name' => 'Bar', 'active' => true];
    $this->post("$areas/draft", ($this->review)() + ['name' => '  ', 'active' => 'yes'])->assertSessionHasErrors(['name', 'active']);
    $this->post("$areas/draft", ($this->review)() + $draft)->assertSessionHasNoErrors();
    $bar = ($this->readiness)()['workAreas'][0];
    expect($bar)->toMatchArray(['draft' => $draft, 'effective' => null, 'queued' => null]);
    $url = "$areas/{$bar['id']}";
    $this->post("$url/apply", ['revision' => $bar['revision']])->assertSessionHasErrors('confirmed');
    $this->post("$url/queue", ['revision' => $bar['revision'], 'confirmed' => true])->assertForbidden();
    $inactive = ['name' => 'Bar', 'active' => false];
    $this->post("$areas/draft", ($this->review)() + $inactive + ['work_area' => $bar['id']])->assertSessionHasNoErrors();
    $this->post("$url/apply", ['revision' => $bar['revision'], 'confirmed' => true])->assertSessionHasErrors('revision');
    $latest = ($this->readiness)()['workAreas'][0];
    expect($latest['effective'])->toBeNull();
    $this->post("$url/apply", ['revision' => $latest['revision'], 'confirmed' => true])->assertSessionHasNoErrors();
    expect(($this->readiness)()['workAreas'][0])->toMatchArray(['effective' => $inactive, 'draft' => null, 'queued' => null]);
    $this->post("$areas/draft", ($this->review)() + ['name' => 'Kitchen', 'active' => true])->assertSessionHasNoErrors();
    $before = ($this->readiness)();
    expect($before['blockers'])->toBe([])->and($before['periodStartedAt'])->toBeNull();
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    $after = ($this->readiness)();
    expect($after['state'])->toBe('active')->and($after['workAreas'][0]['effective'])->toBe($inactive)
        ->and($after['workAreas'][1])->toMatchArray(['effective' => null, 'queued' => null, 'draft' => ['name' => 'Kitchen', 'active' => true]]);
    $kitchen = $after['workAreas'][1];
    $this->post("$areas/{$kitchen['id']}/apply", ['revision' => $kitchen['revision'], 'confirmed' => true])->assertForbidden();
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('applies a product assignment only after review and never includes a draft removal in activation', function () {
    $this->branch->selectServiceModes(false, true);
    $area = $this->branch->workAreas()->make();
    $area->saveDraft($this->branch, 'Bar', true);
    $url = "$this->url/area-assignments";
    $target = ['product' => $this->product->id, 'area' => $area->id];
    $this->post("$url/draft", ($this->review)() + $target)->assertSessionHasErrors('area');
    $area->applyInitial($this->branch);
    $this->post("$url/draft", ($this->review)() + $target)->assertSessionHasNoErrors();
    $read = fn () => ($this->readiness)()['areaAssignments'][0];
    $draft = $read();
    expect($draft)->toMatchArray(['areaId' => null, 'draft' => ['areaId' => $area->id, 'valid' => true], 'queued' => null]);
    $row = "$url/{$draft['id']}";
    $review = ['revision' => $draft['revision'], 'confirmed' => true];
    $this->post("$row/apply", ['revision' => $draft['revision']])->assertSessionHasErrors('confirmed');
    $this->post("$row/queue", $review)->assertForbidden();
    $area->saveDraft($this->branch, 'Cold station', true);
    $area->applyInitial($this->branch);
    $this->post("$row/apply", $review)->assertSessionHasErrors('revision');
    expect($read()['areaId'])->toBeNull();
    $area->saveDraft($this->branch, 'Cold station', false);
    $deactivation = ['revision' => ($this->readiness)()['workAreas'][0]['revision'], 'confirmed' => true];
    $this->post("$row/apply", ['revision' => $read()['revision'], 'confirmed' => true])->assertSessionHasNoErrors();
    expect($read()['appliedAt'])->toContain('America/Monterrey');
    $this->post("$this->url/work-areas/$area->id/apply", $deactivation)->assertSessionHasErrors('revision');
    $activation = ($this->confirm)();
    $this->post("$url/draft", ($this->review)() + ['product' => $this->product->id])->assertSessionHasErrors('area');
    $this->post("$url/draft", ($this->review)() + ['product' => $this->product->id, 'area' => null])->assertSessionHasNoErrors();
    $this->post("$this->url/activate", $activation)->assertSessionHasErrors('revision');
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    $this->post("$row/apply", ['revision' => $read()['revision'], 'confirmed' => true])->assertForbidden();
    expect($read())->toMatchArray(['areaId' => $area->id, 'draft' => ['areaId' => null, 'valid' => true], 'queued' => null]);
    $this->get('/parrilla/menu/centro')->assertSee('Water')->assertDontSee('Cold station');
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('requires an explicit mode even with applied tables and never infers one from branch creation', function () {
    $this->branch->tables()->create(['name' => '1'])->forceFill(['is_active' => true, 'applied_at' => now()])->save();
    expect(($this->readiness)())->toMatchArray(['tableService' => false, 'takeaway' => false, 'blockers' => ['modes'], 'activationRevision' => null]);
    $this->put("$this->url/modes", ($this->review)() + ['takeaway' => true])->assertSessionHasErrors('table_service');
    $this->post("$this->url/activate", ($this->review)() + ['confirmed' => true, 'takeaway' => true])->assertSessionHasErrors('revision');
    expect($this->branch->fresh()->state())->toBe(BranchState::Pending);
});

it('opens only the confirmed takeaway branch and shows the published price even when the draft price is cleared', function () {
    $plaza = $this->restaurant->createPendingBranch('plaza');
    $plaza->forceFill($this->profile + ['takeaway' => true])->save();
    $this->product->update(['name' => 'Draft', 'price' => null]);
    $this->put("$this->url/modes", ($this->review)() + ['table_service' => false, 'takeaway' => true, 'is_active' => true])->assertSessionHasNoErrors();
    $review = ($this->confirm)();
    $this->post("$this->url/activate", ['revision' => $review['revision']])->assertSessionHasErrors('confirmed');
    $this->post("$this->index/branches/plaza/activate", $review)->assertSessionHasErrors('revision');
    $this->get('/parrilla/menu/centro')->assertSee('not available yet')->assertDontSee('Water');
    $permissions = app(EffectivePermissions::class);
    expect($permissions->availableServiceBranches($this->restaurant, $this->owner))->toBe([]);
    $this->post("$this->url/activate", $review)->assertRedirect($this->index)->assertSessionHasNoErrors();
    $this->get('/parrilla/menu/centro')->assertSee('Water')->assertSee('MXN 0.00')->assertDontSee('Draft');
    expect($this->branch->fresh()->resource_period_started_at)->not->toBeNull()
        ->and($plaza->fresh()->state())->toBe(BranchState::Pending)
        ->and(array_column($permissions->availableServiceBranches($this->restaurant, $this->owner), 'id'))->toBe([$this->branch->id]);
    $this->post("$this->url/activate", $review)->assertSessionHasErrors('revision');
    $this->put("$this->url/modes", ($this->review)() + ['table_service' => true, 'takeaway' => false])->assertForbidden();
    $this->post("$this->url/tables/draft", ($this->review)() + ['name' => 'After launch'])->assertSessionHasNoErrors();
    $draft = $this->branch->tables()->sole();
    $this->post("$this->url/tables/apply", ($this->review)() + ['draft' => $draft->id, 'confirmed' => true])->assertForbidden();
    expect($draft->fresh()->applied_at)->toBeNull()->and(($this->readiness)()['tableService'])->toBeFalse();
});

it('requires an applied active table in this branch for :dataset', function (bool $takeaway) {
    $plaza = $this->restaurant->createPendingBranch('plaza');
    $plaza->tables()->create(['name' => 'Window'])->forceFill(['is_active' => true, 'applied_at' => now()])->save();
    $this->branch->tables()->create(['name' => 'Inactive'])->forceFill(['applied_at' => now()])->save();
    $this->put("$this->url/modes", ($this->review)() + ['table_service' => true, 'takeaway' => $takeaway])->assertSessionHasNoErrors();
    $this->post("$this->url/tables/draft", ($this->review)() + ['name' => 'Window', 'is_active' => true, 'applied_at' => now()])->assertSessionHasNoErrors();
    $draft = $this->branch->tables()->whereNull('applied_at')->sole();
    $apply = ['draft' => $draft->id, 'confirmed' => true];
    $old = ($this->review)();
    $this->post("$this->url/tables/draft", $old + ['name' => '  Window  '])->assertSessionHasErrors('name');
    $this->post("$this->index/branches/plaza/tables/apply", $old + $apply)->assertNotFound();
    $this->post("$this->url/tables/draft", $old + ['name' => '12', 'draft' => $draft->id])->assertSessionHasNoErrors();
    $this->post("$this->url/tables/apply", $old + $apply)->assertSessionHasErrors('revision');
    $this->post("$this->url/tables/apply", ($this->review)() + ['draft' => $draft->id])->assertSessionHasErrors('confirmed');
    expect(($this->readiness)())->toMatchArray(['blockers' => ['table'], 'activationRevision' => null, 'takeaway' => $takeaway]);
    $this->post("$this->url/activate", ($this->review)() + ['confirmed' => true])->assertSessionHasErrors('revision');
    $this->post("$this->url/tables/apply", ($this->review)() + $apply)->assertSessionHasNoErrors();
    expect($draft->fresh()->is_active)->toBeTrue()->and($this->branch->fresh()->state())->toBe(BranchState::Pending);
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    expect($this->branch->fresh()->state())->toBe(BranchState::Active);
})->with(['table service alone' => false, 'mixed service' => true]);

it('lets the owner rename an applied table before activation without applying another draft at launch', function () {
    $this->branch->selectServiceModes(true, false);
    $table = $this->branch->tables()->create(['name' => 'Porch']);
    $url = "$this->url/tables/$table->id/name/confirm";
    $review = fn () => ['revision' => ($this->readiness)()['tables'][0]['revision'], 'confirmed' => true];
    $this->post($url, $review() + ['timing' => 'now'])->assertForbidden();
    $this->branch->applyInitialTable($table->id);
    $this->post("$this->url/tables/draft", ($this->review)() + ['draft' => $table->id, 'name' => 'Courtyard'])->assertSessionHasNoErrors();
    $this->post($url, $review() + ['timing' => 'cutoff'])->assertForbidden();
    $this->post($url, $review() + ['timing' => 'now'])->assertSessionHasNoErrors();
    $activation = ($this->confirm)();
    $this->post("$this->url/tables/draft", ($this->review)() + ['draft' => $table->id, 'name' => '12'])->assertSessionHasNoErrors();
    $this->post("$this->url/activate", $activation)->assertSessionHasErrors('revision');
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    expect(($this->readiness)()['tables'][0])->toMatchArray(['name' => 'Courtyard', 'draftName' => '12', 'queuedName' => null, 'active' => true]);
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('lets the owner explicitly switch to takeaway without applying a table draft', function () {
    $this->branch->selectServiceModes(true, true);
    $table = $this->branch->tables()->create(['name' => 'Patio']);
    expect(($this->readiness)()['blockers'])->toBe(['table']);
    $this->put("$this->url/modes", ($this->review)() + ['table_service' => false, 'takeaway' => true])->assertSessionHasNoErrors();
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    $this->post("$this->url/tables/apply", ($this->review)() + ['draft' => $table->id, 'confirmed' => true])->assertForbidden();
    expect($table->fresh()->applied_at)->toBeNull()->and($this->branch->fresh()->state())->toBe(BranchState::Active);
});

it('rejects the old activation review when :dataset', function (string $change, array $blockers) {
    $this->branch->selectServiceModes(true, false);
    $table = $this->branch->tables()->create(['name' => 'Corner']);
    $this->branch->applyInitialTable($table->id);
    $review = ($this->confirm)();
    match ($change) {
        'profile' => $this->branch->forceFill(['time_zone' => null])->save(),
        'mode' => $this->branch->selectServiceModes(true, true),
        'table' => $table->fresh()->forceFill(['is_active' => false])->save(),
        'menu' => $this->delete("$this->item/publication")->assertSessionHasNoErrors(),
        'price' => $this->product->saveAndPublish(['price' => '12'], $this->product->draftRevision()),
    };
    $this->post("$this->url/activate", $review)->assertSessionHasErrors('revision');
    expect(($this->readiness)()['blockers'])->toBe($blockers)->and($this->branch->fresh()->state())->toBe(BranchState::Pending);
    $this->get('/parrilla/menu/centro')->assertDontSee('Water');
})->with([
    'the time zone is cleared' => ['profile', ['profile']], 'another mode is added' => ['mode', []],
    'the only table becomes inactive' => ['table', ['table']], 'the last offer becomes a draft' => ['menu', ['menu']],
    'the published price changes' => ['price', []],
]);

it('preserves a pending profile edit when the published menu changes in another tab', function () {
    $this->branch->selectServiceModes(false, true);
    $settings = ($this->review)();
    $this->delete("$this->item/publication")->assertSessionHasNoErrors();
    $this->put("$this->url/location", $settings + ['time_zone' => 'America/Monterrey', 'city' => 'San Pedro'])->assertSessionHasNoErrors();
    expect(($this->readiness)()['blockers'])->toBe(['menu'])->and($this->branch->fresh()->location['city'])->toBe('San Pedro');
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('does not use another restaurant’s menu or an offer missing its published price', function () {
    $this->branch->selectServiceModes(false, true);
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $other->forceFill(['currency' => 'MXN'])->save();
    $offer = $other->products()->create(['name' => 'Soup', 'currency' => 'MXN', 'price' => '1', 'category_id' => $other->categories()->create(['name' => 'Lunch'])->id]);
    $offer->publish($offer->draftRevision());
    $this->product->forceFill(['published' => ['category' => 'Drinks', 'name' => 'Water', 'price' => null]])->save();
    expect(($this->readiness)()['blockers'])->toBe(['menu']);
});

it('refuses confirmation after the owner loses :dataset', function (string $loss) {
    $this->branch->selectServiceModes(false, true);
    $review = ($this->confirm)();
    if ($loss === 'employment') {
        $this->restaurant->memberships()->update(['status' => EmploymentStatus::Inactive]);
        $readiness = app(BranchAvailability::class)->reviews($this->restaurant, [$this->branch]);
        expect($readiness[$this->branch->id]['blockers'])->toBe(['staff']);
    } else {
        $this->owner->forceFill(['email_verified_at' => null])->save();
    }
    $this->post("$this->url/activate", $review)->assertForbidden();
    expect($this->branch->fresh()->state())->toBe(BranchState::Pending);
})->with(['employment', 'email verification']);

it('rechecks suspended branches without applying pending tables or starting another resource period', function () {
    $this->branch->selectServiceModes(true, true);
    $draft = $this->branch->tables()->create(['name' => 'Later']);
    $period = now()->subDays(3)->startOfSecond();
    $this->branch->forceFill(['suspended_at' => now(), 'resource_period_started_at' => $period])->save();
    expect(($this->readiness)()['blockers'])->toBe(['table']);
    $this->post("$this->url/activate", ($this->review)() + ['confirmed' => true])->assertSessionHasErrors('revision');
    $this->post("$this->url/tables/apply", ($this->review)() + ['draft' => $draft->id, 'confirmed' => true])->assertForbidden();
    expect($this->branch->fresh()->state())->toBe(BranchState::Suspended);
    $this->branch->tables()->create(['name' => 'Original'])->forceFill(['is_active' => true, 'applied_at' => $period])->save();
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    $this->branch->refresh();
    expect($this->branch->state())->toBe(BranchState::Active)->and($this->branch->suspended_at)->toBeNull()
        ->and($this->branch->resource_period_started_at->equalTo($period))->toBeTrue()->and($draft->fresh()->applied_at)->toBeNull();
});

it('allows employee and PIN preparation but denies both Service entry modes while the branch is :dataset', function (bool $suspend) {
    $this->branch->selectServiceModes(false, true);
    if ($suspend) {
        $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
        $this->post("$this->url/suspend", ($this->suspension)())->assertSessionHasNoErrors();
    }
    ($this->prepareEmployee)(User::factory()->create(['name' => 'Lina']), [$this->branch->id]);
    $device = ServiceTerminal::forceCreate(['name' => 'Desk', 'branch_id' => $this->branch->id,
        'authorized_at' => now()->subDays(5), 'credential_hash' => hash('sha256', 'desk')]);
    $this->withCredentials()->getJson("/parrilla/branches/{$this->branch->id}/terminals")->assertOk()->assertJsonPath('terminals.0.status', 'authorized');
    $url = "/service/parrilla/branches/{$this->branch->id}";
    $this->get($url)->assertRedirect('/service?unavailable=1');
    $sessions = app(TerminalSessions::class);
    expect(fn () => $sessions->screen($this->restaurant, 'desk'))->toThrow(HttpException::class);
    $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn ($page) => $page->where('branch', 'Parrilla /centro'));
    $this->assertDatabaseEmpty('terminal_employee_sessions');
    $names = array_column($sessions->screen($this->restaurant, 'desk')['names'], 'selection', 'name');
    expect($device->fresh()->expiresAt()->equalTo($device->expiresAt()))->toBeTrue()
        ->and($sessions->unlock($this->restaurant, 'desk', $names['Lina'], '047293'))->toBeTrue();
})->with(['pending' => false, 'suspended' => true]);

it('requires a fresh review of the current Service roster before :dataset', function (bool $operated) {
    $west = $this->restaurant->createPendingBranch('west', 'West');
    $this->put("$this->index/branches/west/headquarters", ($this->review)())->assertSessionHasNoErrors();
    $this->branch->selectServiceModes(false, true);
    if ($operated) {
        $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
    }
    $period = $this->branch->fresh()->resource_period_started_at;
    $roles = app(RoleAdministration::class);
    $create = function (string $name, array $ids) use ($roles) {
        $definition = new RoleDefinition($this->restaurant->id, $name, RoleTemplate::ServiceAccess, $ids ? PermissionScope::NamedBranches : PermissionScope::AllBranches, $ids);

        return $roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    };
    $all = $create('All', []);
    $named = $create('Floor', [$this->branch->id]);
    $other = $create('West', [$west->id]);
    foreach (['Lina' => [$named], 'Eva' => [$all], 'Sol' => [$all, $named], 'Luis' => [$other], 'Inactive' => [$all], 'Removed' => [$named]] as $name => $grants) {
        $people[$name] = User::factory()->create(compact('name'));
        $members[$name] = $this->restaurant->memberships()->create(['user_id' => $people[$name]->id]);
        foreach ($grants as $role) {
            $roles->assign($this->restaurant, $this->owner, $people[$name], $role);
        }
    }
    $this->closeBranch($this->restaurant, $this->branch);
    $members['Inactive']->update(['status' => EmploymentStatus::Inactive]);
    $roles->remove($this->restaurant, $this->owner, $people['Removed'], $named);
    $this->reopenBranch($this->restaurant, $this->branch);
    $review = ($this->readiness)();
    expect($review['state'])->toBe($operated ? 'suspended' : 'pending')
        ->and($review['initialSetup'])->toBe(! $operated)
        ->and($this->branch->fresh()->resource_period_started_at)->toEqual($period)
        ->and(array_column($review['serviceRoster'], 'name'))->toEqualCanonicalizing([$this->owner->name, 'Lina', 'Eva', 'Sol'])
        ->and(collect($review['serviceRoster'])->sole('owner', true)['name'])->toBe($this->owner->name);
    $this->get('/parrilla/menu/centro')->assertDontSee('Water');
    $confirm = ['confirmed' => true, 'revision' => $review['activationRevision']];
    $this->post("$this->url/activate", $confirm)->assertSessionHasErrors('revision');
    $roles->remove($this->restaurant, $this->owner, $people['Lina'], $named);
    $this->post("$this->url/activate", $confirm + ['access_reviewed' => true])->assertSessionHasErrors('revision');
    $this->get('/parrilla/menu/centro')->assertDontSee('Water');
    expect(array_column(($this->readiness)()['serviceRoster'], 'name'))->toEqualCanonicalizing([$this->owner->name, 'Eva', 'Sol']);
    $this->post("$this->url/activate", ($this->confirm)() + ['access_reviewed' => true])->assertSessionHasNoErrors();
    expect(($this->readiness)()['serviceRoster'])->toBeNull()
        ->and(app(EffectivePermissions::class)->hasAvailableServiceAccess($this->restaurant, $people['Lina'], $this->branch))->toBeFalse();
    $this->get('/parrilla/menu/centro')->assertSee('Water');
})->with(['first activation after reopening' => false, 'reactivation after reopening' => true]);

describe('after activation', function () {
    beforeEach(function () {
        $this->branch->selectServiceModes(false, true);
        $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
        $this->withdraw = fn () => $this->delete("$this->item/publication")->assertRedirect($this->item)->assertSessionHasNoErrors();
    });

    it('requires confirmation for the reviewed active branch and rejects a replay after reactivation', function () {
        $other = $this->restaurant->createPendingBranch('west');
        $review = ($this->suspension)();
        $this->post("$this->url/suspend", ['revision' => $review['revision']])->assertSessionHasErrors('confirmed');
        $this->post("$this->index/branches/west/suspend", $review)->assertSessionHasErrors('revision');
        expect($other->fresh()->state())->toBe(BranchState::Pending);
        $other->update(['is_active' => true]);
        $this->post("$this->index/branches/west/suspend", $review)->assertSessionHasErrors('revision');
        $this->patch($this->url, ($this->review)() + ['name' => 'Central'])->assertSessionHasNoErrors();
        $this->post("$this->url/suspend", $review)->assertSessionHasErrors('revision');
        $this->get('/parrilla/menu/centro')->assertSee('Water');

        $current = ($this->suspension)();
        $this->post("$this->url/suspend", $current)->assertRedirect($this->index)->assertSessionHasNoErrors();
        $this->post("$this->url/suspend", $current)->assertSessionHasErrors('revision');
        expect(($this->readiness)())->toMatchArray(['state' => 'suspended', 'suspensionRevision' => null, 'headquarters' => true]);
        $this->get('/parrilla/menu/centro')->assertSee('temporarily out of service')->assertDontSee('Water')->assertDontSee('MXN');
        $this->get('/parrilla/menu/west')->assertSee('Water');
        $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
        $this->post("$this->url/suspend", $current)->assertSessionHasErrors('revision');
        $this->get('/parrilla/menu/centro')->assertSee('Water');
    });

    it('allows suspension after losing the menu but rechecks current readiness before reactivation', function () {
        ($this->withdraw)();
        $this->post("$this->url/suspend", ($this->suspension)())->assertSessionHasNoErrors();
        expect(($this->readiness)())->toMatchArray(['blockers' => ['menu'], 'activationRevision' => null]);
        $this->post("$this->item/publish", ['reviewed_draft' => $this->product->draftRevision()])->assertSessionHasNoErrors();
        $review = ($this->confirm)();
        ($this->withdraw)();
        $this->post("$this->url/activate", $review)->assertSessionHasErrors('revision');
        expect($this->branch->fresh()->state())->toBe(BranchState::Suspended);
        $this->get('/parrilla/menu/centro')->assertSee('temporarily out of service');
    });

    it('rejects stale closure and activation reviews across suspension, closure and reopening', function () {
        $west = $this->restaurant->createPendingBranch('west', 'West');
        $west->update(['is_active' => true]);
        $this->put("$this->index/branches/west/headquarters", ($this->review)())->assertSessionHasNoErrors();
        $review = ['revision' => ($this->readiness)()['closureRevision'], 'confirmed' => true, 'password' => 'password'];
        $this->post("$this->url/suspend", ($this->suspension)())->assertSessionHasNoErrors();
        $this->post("$this->url/close", $review)->assertSessionHasErrors('revision');
        $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
        $this->post("$this->url/close", $review)->assertSessionHasErrors('revision');
        $this->get('/parrilla/menu/centro')->assertSee('Water');
        $this->post("$this->url/suspend", ($this->suspension)())->assertSessionHasNoErrors();
        $reactivate = ($this->confirm)();
        $this->closeBranch($this->restaurant, $this->branch);
        $this->post("$this->url/activate", $reactivate)->assertForbidden();
        $this->get('/parrilla/menu/centro')->assertOk()->assertSee('closed')->assertSee('/parrilla/menu/west')
            ->assertDontSee('Water')->assertDontSee('MXN');
        $this->get('/parrilla/menu/west')->assertSee('Water');
        expect($this->branch->fresh()->state())->toBe(BranchState::Closed);
        $this->reopenBranch($this->restaurant, $this->branch);
        $this->post("$this->url/activate", $reactivate + ['access_reviewed' => true])->assertSessionHasErrors('revision');
        $review = ($this->confirm)() + ['access_reviewed' => true];
        ($this->withdraw)();
        $this->post("$this->url/activate", $review)->assertSessionHasErrors('revision');
        expect(($this->readiness)())->toMatchArray(['state' => 'suspended', 'blockers' => ['menu']]);
    });

    it('ends only the affected terminal sessions and preserves unrelated access and deadlines on :dataset', function (bool $closure) {
        $employee = User::factory()->create(['name' => 'Lina']);
        $west = $this->restaurant->createPendingBranch('west', 'West');
        $west->update(['is_active' => true]);
        $this->put("$this->index/branches/west/headquarters", ($this->review)())->assertSessionHasNoErrors();
        $other = app(CreateTeam::class)->handle($employee, 'Other', 'other', 'centro');
        $elsewhere = $other->branches()->sole();
        $elsewhere->update(['is_active' => true]);
        $member = ($this->prepareEmployee)($employee, [$this->branch->id, $west->id]);
        $personal = "/service/parrilla/branches/{$this->branch->id}";
        $sessions = app(TerminalSessions::class);
        $screen = fn ($key) => $sessions->screen($this->restaurant, $key);
        $selection = fn ($key) => array_column($screen($key)['names'], 'selection', 'name')['Lina'];
        foreach (['west' => $west, 'desk' => $this->branch, 'bar' => $this->branch] as $key => $branch) {
            $devices[$key] = ServiceTerminal::forceCreate(['name' => $key, 'branch_id' => $branch->id,
                'authorized_at' => now()->subDays(10), 'credential_hash' => hash('sha256', $key)]);
            expect($sessions->unlock($this->restaurant, $key, $selection($key), '047293'))->toBeTrue();
        }
        $deadlines = fn () => [PersonalServiceSession::sole()->only(['idle_expires_at', 'absolute_expires_at']),
            DashboardSession::sole()->only(['idle_expires_at', 'absolute_expires_at']), ServiceTerminal::orderBy('id')->pluck('authorized_at')->all()];
        $before = $deadlines();
        $unaffected = DB::table('terminal_employee_sessions')->where('terminal_id', $devices['west']->id)->sole();
        $closed = array_fill_keys(Branch::WEEKDAYS, ['mode' => 'closed', 'periods' => []]);
        $this->put("$this->url/hours", ($this->review)() + ['hours' => $closed])->assertSessionHasNoErrors();
        $this->get($personal)->assertOk();
        expect($screen('desk')['actor']['name'])->toBe('Lina');
        $this->put("$this->url/hours", ($this->review)() + ['hours' => $this->profile['weekly_hours']])->assertSessionHasNoErrors();

        DB::table('service_pin_retries')->insert(['membership_id' => $member->id, 'failures' => 4]);
        if ($closure) {
            $this->closeBranch($this->restaurant, $this->branch);
        } else {
            $this->post("$this->url/suspend", ($this->suspension)())->assertSessionHasNoErrors();
        }
        expect(DB::table('terminal_employee_sessions')->sole())->toEqual($unaffected)
            ->and(fn () => $screen('desk'))->toThrow(HttpException::class)
            ->and($screen('west')['actor']['name'])->toBe('Lina');
        $this->get($personal)->assertRedirect('/service?unavailable=1');
        $this->get("/service/parrilla/branches/$west->id")->assertInertia(fn ($page) => $page->where('branch', 'West'));
        $this->get("/service/other/branches/$elsewhere->id")->assertInertia(fn ($page) => $page->where('restaurant', 'Other'));
        $this->get('/parrilla/dashboard')->assertOk();
        if ($closure) {
            $this->reopenBranch($this->restaurant, $this->branch);
            $this->get($personal)->assertRedirect('/service?unavailable=1');
            expect(fn () => $screen('desk'))->toThrow(HttpException::class);
        }
        $this->post("$this->url/activate", ($this->confirm)() + ['access_reviewed' => $closure])->assertSessionHasNoErrors();
        $this->get($personal)->assertOk();
        expect($screen('desk')['actor'])->toBeNull()->and($screen('bar')['actor'])->toBeNull();
        expect(DB::table('terminal_employee_sessions')->sole())->toEqual($unaffected)
            ->and($deadlines())->toEqual($before);
        $this->assertDatabaseHas('service_pin_retries', ['membership_id' => $member->id, 'failures' => 4]);
        expect($sessions->unlock($this->restaurant, 'desk', $selection('desk'), '047293'))->toBeTrue();
    })->with(['suspension' => false, 'closure' => true]);

    it('keeps a PIN pause and rejects a terminal whose authorization expired during :dataset', function (bool $closure) {
        $this->time = app(DatabaseClock::class)->now();
        $clock = Mockery::mock(DatabaseClock::class);
        $clock->allows('now')->andReturnUsing(fn () => $this->time);
        $this->app->instance(DatabaseClock::class, $clock);
        ($this->prepareEmployee)(User::factory()->create(['name' => 'Lina']), [$this->branch->id]);
        $sessions = app(TerminalSessions::class);
        $selection = fn ($key) => array_column($sessions->screen($this->restaurant, $key)['names'], 'selection', 'name')['Lina'];
        foreach (['desk' => $this->time, 'bar' => $this->time->subDays(30)->addMinute()] as $key => $start) {
            ServiceTerminal::forceCreate(['name' => $key, 'branch_id' => $this->branch->id, 'authorized_at' => $start, 'credential_hash' => hash('sha256', $key)]);
        }
        $old = $selection('bar');
        $desk = $selection('desk');
        for ($failure = 0; $failure < 5; $failure++) {
            expect($sessions->unlock($this->restaurant, 'desk', $desk, '999999'))->toBeFalse();
        }
        $pause = DB::table('service_pin_retries')->sole();
        if ($closure) {
            $this->restaurant->createPendingBranch('west');
            $this->put("$this->index/branches/west/headquarters", ($this->review)())->assertSessionHasNoErrors();
            $this->closeBranch($this->restaurant, $this->branch);
        } else {
            $this->post("$this->url/suspend", ($this->suspension)())->assertSessionHasNoErrors();
        }
        $this->time = $this->time->addMinute();
        if ($closure) {
            $this->reopenBranch($this->restaurant, $this->branch);
        }
        $this->post("$this->url/activate", ($this->confirm)() + ['access_reviewed' => $closure])->assertSessionHasNoErrors();
        expect(fn () => $sessions->unlock($this->restaurant, 'bar', $old, '047293'))->toThrow(HttpException::class)
            ->and($selection('desk'))->not->toBe($desk)
            ->and($sessions->unlock($this->restaurant, 'desk', $selection('desk'), '047293'))->toBeFalse()
            ->and(DB::table('service_pin_retries')->sole())->toEqual($pause);
        $this->time = $this->time->addMinutes(4);
        expect($sessions->unlock($this->restaurant, 'desk', $desk, '047293'))->toBeFalse()
            ->and($sessions->unlock($this->restaurant, 'desk', $selection('desk'), '047293'))->toBeTrue();
    })->with(['suspension' => false, 'closure' => true]);

    it('emails the owner once per loss of the last priced item and clears the warning silently on recovery', function () {
        $tea = $this->restaurant->products()->create(['name' => 'Tea', 'price' => '12', 'currency' => 'MXN', 'category_id' => $this->product->category_id]);
        $tea->publish($tea->draftRevision());
        $this->delete("/parrilla/products/$tea->id/publication")->assertSessionHasNoErrors();
        $this->assertDatabaseEmpty('branch_readiness_notices');
        $this->get('/parrilla/menu/centro')->assertSee('Water')->assertSee('MXN 0.00');

        ($this->withdraw)();
        $this->get('/parrilla/menu/centro')->assertSee('Branch: centro')->assertSee('Drinks')->assertSee('No products are available')->assertDontSee('Water');
        expect(($this->readiness)())->toMatchArray(['state' => 'active', 'blockers' => ['menu']]);
        ($this->withdraw)();
        $this->put("$this->url/location", ($this->review)() + ['city' => 'San Pedro', 'time_zone' => 'America/Monterrey'])->assertSessionHasNoErrors();
        expect(($this->readiness)()['blockers'])->toBe(['menu']);
        $this->assertDatabaseCount('branch_readiness_notices', 1);
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        expect($messages)->toBeEmpty();
        $this->artisan('employees:deliver')->assertSuccessful();
        $this->artisan('employees:deliver')->assertSuccessful();
        $email = $messages->sole()->getOriginalMessage();
        expect($email->getTo())->toHaveCount(1)->and($email->getTo()[0]->getAddress())->toBe($this->owner->email)
            ->and($email->getTextBody())->toContain('Restaurant: Parrilla', 'Branch: Parrilla /centro', 'Published menu', route('establishment.index', $this->restaurant))
            ->not->toContain($this->owner->name, 'Stall 12', 'San Pedro', 'PIN', 'token=');

        $this->post("$this->item/publish", ['reviewed_draft' => $this->product->draftRevision()])->assertSessionHasNoErrors();
        expect(($this->readiness)())->toMatchArray(['state' => 'active', 'blockers' => []]);
        $this->artisan('employees:deliver')->assertSuccessful();
        expect($messages)->toHaveCount(1);
        ($this->withdraw)();
        $this->artisan('employees:deliver')->assertSuccessful();
        expect($messages)->toHaveCount(2);
    });

    it('counts only offers with a valid published price when the owner withdraws an item', function () {
        $tea = $this->restaurant->products()->create(['name' => 'Tea', 'price' => '12', 'currency' => 'MXN', 'category_id' => $this->product->category_id]);
        $invalid = ['name' => 'Tea', 'category' => 'Drinks', 'price' => '12.345'];
        $tea->forceFill(['published' => $invalid])->save();
        $this->delete("/parrilla/products/$tea->id/publication")->assertSessionHasNoErrors();
        $this->assertDatabaseEmpty('branch_readiness_notices');

        $tea->refresh()->forceFill(['published' => $invalid])->save();
        ($this->withdraw)();
        $this->get('/parrilla/menu/centro')->assertSee('No products are available')->assertDontSee('Tea');
        expect(($this->readiness)()['blockers'])->toBe(['menu']);
        $this->assertDatabaseCount('branch_readiness_notices', 1);
    });

    it('notifies only for active branches of the restaurant that lost its published menu', function () {
        $this->restaurant->createPendingBranch('east')->update(['is_active' => true]);
        $this->restaurant->createPendingBranch('west')->forceFill(['suspended_at' => now()])->save();
        $this->restaurant->createPendingBranch('old')->forceFill(['is_active' => true, 'closed_at' => now()])->save();
        $other = app(CreateTeam::class)->handle($this->owner, 'Other');
        $other->branches()->update(['is_active' => true]);
        ($this->withdraw)();
        $this->artisan('employees:deliver')->assertSuccessful();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        expect($messages)->toHaveCount(2);
        $bodies = $messages->map(fn ($mail) => $mail->getOriginalMessage()->getTextBody())->implode("\n");
        expect($bodies)->toContain('Parrilla /centro', 'Parrilla /east')->not->toContain('/old', '/west', 'Other');
    });

    it('warns once per incomplete profile even when several details go missing and checks every affected branch', function () {
        $other = $this->restaurant->createPendingBranch('east');
        $other->forceFill($this->profile + ['is_active' => true, 'takeaway' => true])->save();
        $this->put("$this->url/location", ($this->review)() + ['city' => null, 'time_zone' => null])->assertSessionHasNoErrors();
        expect(($this->readiness)())->toMatchArray(['blockers' => ['profile'], 'missing' => ['city', 'time zone']]);
        $closed = array_fill_keys(Branch::WEEKDAYS, ['mode' => 'closed', 'periods' => []]);
        $this->put("$this->url/hours", ($this->review)() + ['hours' => $closed])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('branch_readiness_notices', 1);
        $this->put("$this->index/region", ($this->review)() + ['country' => null, 'currency' => 'MXN'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('branch_readiness_notices', 2);
        $this->assertDatabaseHas('branch_readiness_notices', ['branch_id' => $other->id, 'requirement' => 'profile']);
        $this->artisan('employees:deliver')->assertSuccessful();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        expect($messages)->toHaveCount(2);
        foreach ($messages as $message) {
            expect($message->getOriginalMessage()->getTextBody())->toContain('Complete branch profile')->not->toContain('Monterrey', 'Stall 12');
        }
    });

    it('treats a week without an open day as a profile loss and never suspends the branch', function () {
        $closed = array_fill_keys(Branch::WEEKDAYS, ['mode' => 'closed', 'periods' => []]);
        $this->put("$this->url/hours", ($this->review)() + ['hours' => $closed])->assertSessionHasNoErrors();
        expect(($this->readiness)())->toMatchArray(['state' => 'active', 'missing' => ['at least one open day']]);
        $this->put("$this->url/hours", ($this->review)() + ['hours' => $this->profile['weekly_hours']])->assertSessionHasNoErrors();
        expect(($this->readiness)())->toMatchArray(['state' => 'active', 'blockers' => []]);
        $this->assertDatabaseCount('branch_readiness_notices', 1);
    });

    it('leaves the menu empty and the terminal session unchanged when delivery fails and retries only to the new owner', function () {
        config(['auth.service_pin_keys' => base64_encode(random_bytes(32))]);
        $device = ServiceTerminal::forceCreate(['name' => 'Counter', 'branch_id' => $this->branch->id,
            'authorized_at' => now(), 'credential_hash' => hash('sha256', 'proof')]);
        app(ServicePinStore::class)->replace($this->restaurant->memberships()->sole(), '047293');
        $sessions = app(TerminalSessions::class);
        $selection = $sessions->screen($this->restaurant, 'proof')['names'][0]['selection'];
        expect($sessions->unlock($this->restaurant, 'proof', $selection, '047293'))->toBeTrue();
        $before = DB::table('terminal_employee_sessions')->sole();
        ($this->withdraw)();
        $calls = 0;
        Event::listen(MessageSending::class, function () use (&$calls) {
            if (++$calls === 1) {
                throw new TransportException('Private provider diagnostic');
            }
        });
        $this->artisan('employees:deliver')->doesntExpectOutputToContain('Private provider diagnostic')->assertFailed();
        $this->artisan('employees:deliver')->assertSuccessful();
        expect($calls)->toBe(1)->and(($this->readiness)()['blockers'])->toBe(['menu'])
            ->and($sessions->screen($this->restaurant, 'proof')['actor']['name'])->toBe($this->owner->name)
            ->and(DB::table('terminal_employee_sessions')->sole())->toEqual($before)
            ->and($device->fresh()->expiresAt()->equalTo($device->expiresAt()))->toBeTrue();

        $newOwner = User::factory()->create();
        $this->restaurant->memberships()->create(['user_id' => $newOwner->id]);
        $this->restaurant->update(['owner_id' => $newOwner->id]);
        DB::table('branch_readiness_notices')->update(['deliver_at' => now()->subSecond()]);
        $this->artisan('employees:deliver')->assertSuccessful();
        $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        expect($email->getTo()[0]->getAddress())->toBe($newOwner->email);
        $this->get($this->index)->assertForbidden();
        $this->dashboardAs($newOwner, $this->restaurant)->get($this->index)->assertOk();
    });

    it('withholds the notice when :dataset', function (string $reason) {
        ($this->withdraw)();
        match ($reason) {
            'the owner is unverified' => $this->owner->forceFill(['email_verified_at' => null])->save(),
            'the owner is inactive' => $this->restaurant->memberships()->update(['status' => 'inactive']),
            'the restaurant has withdrawn' => $this->restaurant->update(['withdrawn_at' => now()]),
            'the branch has closed' => $this->branch->forceFill(['closed_at' => now()])->save(),
            'the notice has expired' => DB::table('branch_readiness_notices')->update(['created_at' => now()->subDays(31)]),
        };
        $this->artisan('employees:deliver')->assertSuccessful();
        expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
        $this->assertDatabaseHas('branch_readiness_notices', ['deliver_at' => null]);
        $this->artisan('employees:prune')->assertSuccessful();
        $this->assertDatabaseCount('branch_readiness_notices', $reason === 'the notice has expired' ? 0 : 1);
    })->with(['the owner is unverified', 'the owner is inactive', 'the restaurant has withdrawn', 'the branch has closed', 'the notice has expired']);
});
