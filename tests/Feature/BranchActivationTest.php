<?php

use App\Actions\Teams\CreateTeam;
use App\Enums\BranchState;
use App\Enums\EmploymentStatus;
use App\Models\Branch;
use App\Models\ServiceTerminal;
use App\Models\User;
use App\Services\BranchActivation;
use App\Services\EffectivePermissions;
use App\Services\ServicePinStore;
use App\Services\TerminalSessions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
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
        $readiness = app(BranchActivation::class)->reviews($this->restaurant, [$this->branch]);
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

describe('after activation', function () {
    beforeEach(function () {
        $this->branch->selectServiceModes(false, true);
        $this->post("$this->url/activate", ($this->confirm)())->assertSessionHasNoErrors();
        $this->withdraw = fn () => $this->delete("$this->item/publication")->assertRedirect($this->item)->assertSessionHasNoErrors();
    });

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
        $this->restaurant->createPendingBranch('old')->forceFill(['is_active' => true, 'permanently_closed_at' => now()])->save();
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
            'the branch has closed' => $this->branch->forceFill(['permanently_closed_at' => now()])->save(),
            'the notice has expired' => DB::table('branch_readiness_notices')->update(['created_at' => now()->subDays(31)]),
        };
        $this->artisan('employees:deliver')->assertSuccessful();
        expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
        $this->assertDatabaseHas('branch_readiness_notices', ['deliver_at' => null]);
        $this->artisan('employees:prune')->assertSuccessful();
        $this->assertDatabaseCount('branch_readiness_notices', $reason === 'the notice has expired' ? 0 : 1);
    })->with(['the owner is unverified', 'the owner is inactive', 'the restaurant has withdrawn', 'the branch has closed', 'the notice has expired']);
});
