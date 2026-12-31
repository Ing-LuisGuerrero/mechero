<?php

use App\Actions\Teams\CreateTeam;
use App\Data\Seating;
use App\Enums\BranchState;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\User;
use App\Services\ServiceWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Parrilla', 'parrilla', 'centro');
    $this->restaurant->forceFill(['country' => 'MX', 'currency' => 'MXN'])->save();
    $product = $this->restaurant->products()->create(['name' => 'Tea', 'price' => '12', 'currency' => 'MXN',
        'category_id' => $this->restaurant->categories()->create(['name' => 'Drinks'])->id]);
    $product->publish($product->draftRevision());
    $this->period = now()->subDays(5)->startOfSecond();
    $this->branch = $this->restaurant->branches()->sole();
    $this->branch->forceFill(['table_service' => true, 'takeaway' => true, 'is_active' => true, 'resource_period_started_at' => $this->period,
        'time_zone' => 'America/Monterrey', 'location' => ['city' => 'Monterrey', 'address' => 'Market'],
        'weekly_hours' => array_fill_keys(Branch::WEEKDAYS, ['mode' => 'all_day', 'periods' => []])])->save();
    $this->table = $this->branch->tables()->create(['name' => 'Terrace']);
    $this->table->forceFill(['is_active' => true, 'applied_at' => $this->period])->save();
    $this->index = '/parrilla/establishment';
    $this->url = "$this->index/branches/centro/tables";
    $this->cutoffUrl = "$this->index/branches/centro/resource-cutoff";
    $this->areas = "$this->index/branches/centro/work-areas";
    $this->assignments = "$this->index/branches/centro/area-assignments";
    $this->product = $product;
    $this->dashboardAs($this->owner, $this->restaurant)->from($this->index);
    $this->review = fn () => ['revision' => $this->get($this->index)->assertOk()->inertiaProps('revision')];
    $this->view = fn (string $slug = 'centro') => collect($this->get($this->index)->assertOk()->inertiaProps('branches'))->firstWhere('slug', $slug);
    $this->reviewTable = function (DiningTable $table, string $slug = 'centro') {
        $row = collect(($this->view)($slug)['tables'])->firstWhere('id', $table->id);

        return ['revision' => $row['revision'], 'confirmed' => true];
    };
    $this->cutoff = fn () => ['revision' => ($this->view)()['cutoffRevision'], 'confirmed' => true];
    $this->draft = function (bool $active) {
        $this->put("$this->url/{$this->table->id}/availability", ($this->reviewTable)($this->table) + compact('active'))->assertSessionHasNoErrors();
    };
    $this->queue = function (DiningTable $table) {
        $this->post("$this->url/$table->id/queue", ($this->reviewTable)($table))->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->tableName = "$this->url/{$this->table->id}/name";
    $this->saveName = function (string $name) {
        $this->post("$this->url/draft", ($this->review)() + ['draft' => $this->table->id, 'name' => $name])->assertSessionHasNoErrors();
    };
    $this->confirmName = function (string $timing) {
        $this->post("$this->tableName/confirm", ($this->reviewTable)($this->table) + compact('timing'))->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->capacity = "$this->url/{$this->table->id}/capacity";
    $this->saveCapacity = function (?int $capacity) {
        $this->put($this->capacity, ($this->reviewTable)($this->table) + compact('capacity'))->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->queueCapacity = function () {
        $this->post("$this->capacity/confirm", ($this->reviewTable)($this->table) + ['timing' => 'cutoff'])->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->zones = "$this->index/branches/centro/zones";
    $this->move = "$this->url/{$this->table->id}/zone";
    $this->zoneReview = fn (string $timing = 'now') => ($this->review)() + ['confirmed' => true, 'timing' => $timing];
    $this->addZone = function (string $name, string $timing = 'now') {
        $this->post("$this->zones/draft", ($this->review)() + compact('name'))->assertSessionHasNoErrors();
        $zone = $this->branch->zones()->where('draft_name', $name)->sole();
        $this->post("$this->zones/$zone->id/confirm", ($this->zoneReview)($timing))->assertRedirect($this->index)->assertSessionHasNoErrors();

        return $zone->id;
    };
    $this->moveTable = function (?int $zone, string $timing = 'now') {
        $this->post("$this->move/draft", ($this->review)() + compact('zone'))->assertSessionHasNoErrors();
        $this->post("$this->move/confirm", ($this->zoneReview)($timing))->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->saveArea = function (string $name, bool $active, ?int $id = null) {
        $this->post("$this->areas/draft", ($this->review)() + compact('name', 'active') + ['work_area' => $id])->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->areaReview = fn () => ['revision' => ($this->view)()['workAreas'][0]['revision'], 'confirmed' => true];
    $this->saveAssignment = function (?int $area) {
        $this->post("$this->assignments/draft", ($this->review)() + ['product' => $this->product->id, 'area' => $area])->assertRedirect($this->index)->assertSessionHasNoErrors();
    };
    $this->assignmentReview = fn () => ['revision' => ($this->view)()['areaAssignments'][0]['revision'], 'confirmed' => true];
});

it('preserves a seated party but rejects stale seating after an effective deactivation', function (bool $seatFirst) {
    $table = $this->branch->tables()->create(['name' => '5']);
    $table->forceFill(['is_active' => true, 'applied_at' => $this->period])->save();
    $this->table = $table;
    $workspace = app(ServiceWorkspace::class);
    $floor = fn () => $workspace->sections($this->restaurant, $this->owner, $this->branch->fresh());
    $available = $floor()['tables'][0];
    $party = new Seating($table->id, 6, seatingVersion: $available['seatingVersion']);
    $seat = fn () => DB::transaction(fn () => $workspace->saveSeating($this->restaurant, $this->owner, $this->branch->fresh(), $party));
    ($this->draft)(false);
    ($this->queue)($table);
    $cutoff = ($this->cutoff)();
    expect($available['name'])->toBe('5')
        ->and($floor()['tables'][0]['seatingVersion'])->toBe($available['seatingVersion']);
    if ($seatFirst) {
        $configuration = ($this->reviewTable)($table);
        $before = $seat()['tables'][0];
        expect($before['visit']['inactive'])->toBeFalse()
            ->and(($this->reviewTable)($table))->toBe($configuration);
    }
    $this->post($this->cutoffUrl, $cutoff)->assertSessionHasNoErrors();
    $after = $seat();
    expect($after['opened'])->toBeFalse();
    if ($seatFirst) {
        expect($after['tables'][0]['bill'])->toBe($before['bill'])
            ->and($after['tables'][0]['seatingVersion'])->toBeGreaterThan($before['seatingVersion'])
            ->and($after['tables'][0]['visit'])->toMatchArray(['guests' => 6, 'inactive' => true]);
        $correct = fn (int $previous, int $guests) => DB::transaction(fn () => $workspace->saveSeating(
            $this->restaurant, $this->owner, $this->branch->fresh(), new Seating($table->id, $guests, $before['bill']['id'], $previous),
        ));
        expect($correct(6, 10)['result'])->toBe('updated')
            ->and($floor()['tables'][0]['visit'])->toMatchArray(['guests' => 10, 'inactive' => true])
            ->and($floor()['tables'][0]['bill'])->toBe($before['bill']);
        DB::table('bills')->update(['visit_ended_at' => now()]);
        expect($correct(10, 3)['result'])->toBe('stale');
        $this->assertDatabaseCount('guest_count_changes', 1);
    } else {
        $this->assertDatabaseEmpty('bills');
    }
    expect(array_column($floor()['tables'], 'name'))->toBe(['Terrace']);
    $hidden = $floor()['hiddenTableVersions'][$table->id] ?? 0;
    expect($hidden)->toBeGreaterThan($available['seatingVersion']);

    ($this->draft)(true);
    ($this->queue)($table);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $reopened = $seat();
    expect($reopened['opened'])->toBeFalse()
        ->and($reopened['tables'][0]['seatingVersion'])->toBeGreaterThan($hidden);
    $fresh = new Seating($table->id, 4, seatingVersion: $reopened['tables'][0]['seatingVersion']);
    expect(DB::transaction(fn () => $workspace->saveSeating($this->restaurant, $this->owner, $this->branch->fresh(), $fresh))['opened'])->toBeTrue();
})->with([true, false]);

it('rejects invalid capacities without creating a table or overwriting the current value, queue or draft', function (string $capacity) {
    $this->table->forceFill(['capacity' => 4, 'queued_capacity' => ['people' => 6], 'draft_capacity' => ['people' => 8]])->save();
    $message = ['capacity' => 'Enter a whole number from 1 to 99, or leave it blank.'];
    $this->post("$this->url/draft", ($this->review)() + ['name' => 'Window', 'capacity' => $capacity])->assertSessionHasErrors($message);
    $this->put($this->capacity, ($this->reviewTable)($this->table) + compact('capacity'))->assertSessionHasErrors($message);
    $tables = ($this->view)()['tables'];
    expect($tables)->toHaveCount(1)->and($tables[0])->toMatchArray([
        'capacity' => 4, 'queuedCapacity' => ['people' => 6], 'draftCapacity' => ['people' => 8],
    ]);
})->with(['0', '-1', '2.5', '100', 'four', '1e1']);

it('applies only the reviewed capacity, keeps a later draft and records the previous period', function () {
    $this->table->forceFill(['capacity' => 4, 'capacity_changed_at' => $this->period])->save();
    $this->put($this->capacity, ($this->reviewTable)($this->table))->assertSessionHasErrors('capacity');
    ($this->saveCapacity)(6);
    expect(($this->view)()['cutoffRevision'])->toBeNull();
    $review = ($this->reviewTable)($this->table);
    $this->post("$this->capacity/confirm", $review + ['timing' => 'now'])->assertForbidden();
    $this->post("$this->capacity/confirm", $review)->assertSessionHasErrors('timing');
    ($this->queueCapacity)();
    $cutoff = ($this->cutoff)();
    ($this->saveCapacity)(8);
    $this->post("$this->capacity/confirm", $review + ['timing' => 'cutoff'])->assertSessionHasErrors('revision');
    expect(($this->view)()['tables'][0])->toMatchArray(['capacity' => 4, 'queuedCapacity' => ['people' => 6], 'draftCapacity' => ['people' => 8]]);
    $this->post($this->cutoffUrl, $cutoff)->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['tables'][0])->toMatchArray(['capacity' => 6, 'queuedCapacity' => null, 'draftCapacity' => ['people' => 8],
        'capacityChangedAt' => $view['periodStartedAt'], 'active' => true, 'name' => 'Terrace'])
        ->and($this->table->fresh()->applied_at->equalTo($this->period))->toBeTrue()
        ->and($view['blockers'])->toBe([])->and($view['cutoffRevision'])->toBeNull();
    $history = json_decode(DB::table('branch_resource_periods')->sole()->tables, true, flags: JSON_THROW_ON_ERROR);
    expect($history[0])->toMatchArray(['capacity' => 4, 'capacity_changed_at' => $this->period->toISOString()]);
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('keeps a new table and its initial capacity together when removing and restoring the queue', function () {
    $this->post("$this->url/draft", ($this->review)() + ['name' => 'Window', 'capacity' => 99])->assertSessionHasNoErrors();
    $new = $this->branch->tables()->where('name', 'Window')->sole();
    ($this->queue)($new);
    $old = ($this->cutoff)();
    $review = ($this->reviewTable)($new);
    $this->delete("$this->url/$new->id/capacity/queue", $review)->assertForbidden();
    $this->delete("$this->url/$new->id/queue", $review)->assertSessionHasNoErrors();
    expect(($this->view)()['tables'][1])->toMatchArray(['capacity' => null, 'appliedAt' => null, 'draftCapacity' => ['people' => 99], 'queuedCapacity' => null]);
    ($this->queue)($new);
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    expect($new->fresh()->capacity)->toBeNull();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['tables'][1])->toMatchArray(['capacity' => 99, 'active' => true, 'queuedCapacity' => null, 'draftCapacity' => null,
        'appliedAt' => $view['periodStartedAt'], 'capacityChangedAt' => $view['periodStartedAt']]);
});

it('lets the owner replace and remove a queued capacity without losing an explicit draft to clear it', function () {
    $this->branch->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    $this->table->forceFill(['is_active' => false, 'capacity' => 4])->save();
    ($this->saveCapacity)(6);
    $this->post("$this->capacity/confirm", ($this->reviewTable)($this->table) + ['timing' => 'now'])->assertForbidden();
    ($this->queueCapacity)();
    $old = ($this->cutoff)();
    ($this->saveCapacity)(8);
    ($this->queueCapacity)();
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    ($this->saveCapacity)(null);
    $this->delete("$this->capacity/queue", ($this->reviewTable)($this->table))->assertSessionHasNoErrors();
    expect(($this->view)()['tables'][0])->toMatchArray(['capacity' => 4, 'draftCapacity' => ['people' => null], 'queuedCapacity' => null]);
    ($this->queueCapacity)();
    ($this->saveCapacity)(3);
    ($this->saveCapacity)(4);
    ($this->saveName)('Bar');
    ($this->confirmName)('now');
    ($this->moveTable)(($this->addZone)('Patio'));
    expect(($this->view)()['tables'][0])->toMatchArray(['name' => 'Bar', 'capacity' => 4, 'draftCapacity' => null, 'queuedCapacity' => ['people' => null]]);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $after = ($this->view)();
    expect($after['state'])->toBe('suspended')->and($after['tables'][0])->toMatchArray(['capacity' => null, 'active' => false, 'queuedCapacity' => null]);
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('rejects every change in a mixed cutoff when the queued capacity is invalid', function (array $invalid) {
    ($this->draft)(false);
    ($this->queue)($this->table);
    $this->table->forceFill(['capacity' => 4, 'queued_capacity' => $invalid])->save();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    expect($this->table->fresh()->capacity)->toBe(4)->and($this->table->fresh()->is_active)->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
})->with([[['people' => 100]], [['people' => '5']], [[]]]);

it('reserves current, queued and draft zone names only in their own branch', function () {
    $id = ($this->addZone)('Patio');
    $draft = "$this->zones/draft";
    $this->post($draft, ($this->review)() + ['zone' => $id, 'name' => 'Garden'])->assertSessionHasNoErrors();
    $this->post("$this->zones/$id/confirm", ($this->zoneReview)('cutoff'))->assertSessionHasNoErrors();
    $this->post($draft, ($this->review)() + ['zone' => $id, 'name' => 'Courtyard'])->assertSessionHasNoErrors();
    foreach ([' Patio ', 'Garden', 'Courtyard', '  '] as $name) {
        $this->post($draft, ($this->review)() + compact('name'))->assertSessionHasErrors('name');
    }
    $east = $this->restaurant->createPendingBranch('east');
    $this->post("$this->index/branches/east/zones/draft", ($this->review)() + ['name' => 'Patio'])->assertSessionHasNoErrors();
    $foreign = $east->zones()->sole();
    $this->post("$this->zones/$foreign->id/confirm", ($this->zoneReview)())->assertNotFound();
    $this->post($draft, ($this->review)() + ['zone' => $foreign->id, 'name' => 'Other'])->assertNotFound();
    $this->post("$this->index/branches/east/zones/$foreign->id/confirm", ($this->zoneReview)())->assertSessionHasNoErrors();
    $this->post("$this->move/draft", ($this->review)() + ['zone' => $foreign->id])->assertSessionHasErrors('zone');
    $review = ($this->cutoff)();
    $this->post("$this->zones/$id/confirm", ($this->zoneReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $review)->assertSessionHasErrors('revision');
    expect(($this->view)()['zones'][0])->toMatchArray(['name' => 'Courtyard', 'queued' => ['name' => 'Garden'], 'draft' => null]);
    $this->delete("$this->zones/$id/queue", ($this->zoneReview)())->assertSessionHasNoErrors();
    expect(($this->view)()['zones'][0])->toMatchArray(['name' => 'Courtyard', 'queued' => null, 'draft' => ['name' => 'Garden']]);
    $this->delete("$this->zones/$id/draft", ($this->zoneReview)())->assertSessionHasNoErrors();
    expect(($this->view)()['cutoffRevision'])->toBeNull()->and($foreign->fresh()->name)->toBe('Patio');
});

it('keeps inactive tables assigned until explicitly moved and deletes an empty zone only after fresh review', function () {
    $this->table->forceFill(['is_active' => false])->save();
    $id = ($this->addZone)('Patio');
    $delete = ['zone' => $id, 'delete' => true];
    $this->post("$this->zones/draft", ($this->review)() + ['zone' => $id])->assertSessionHasErrors('name');
    $this->post("$this->zones/draft", ($this->review)() + $delete)->assertSessionHasNoErrors();
    $stale = ($this->zoneReview)();
    ($this->moveTable)($id);
    $confirm = "$this->zones/$id/confirm";
    $this->post($confirm, $stale)->assertSessionHasErrors('revision');
    $this->post($confirm, ($this->zoneReview)())->assertSessionHasErrors('revision');
    $this->delete("$this->zones/$id/draft", ($this->zoneReview)())->assertSessionHasNoErrors();
    $this->post("$this->zones/draft", ($this->review)() + $delete)->assertSessionHasErrors('revision');
    $this->post("$this->move/draft", ($this->review)())->assertSessionHasErrors('zone');
    $this->post("$this->move/draft", ($this->review)() + ['zone' => null])->assertSessionHasNoErrors();
    $this->post("$this->move/confirm", ($this->review)() + ['confirmed' => true])->assertSessionHasErrors('timing');
    $row = ($this->view)()['tables'][0];
    expect($row)->toMatchArray(['zoneId' => $id, 'active' => false, 'draftZone' => ['id' => null, 'valid' => true]])
        ->and($row['zoneChangedAt'])->toContain('America/Monterrey');
    $this->post("$this->move/confirm", ($this->zoneReview)())->assertSessionHasNoErrors();
    $this->post("$this->zones/draft", ($this->review)() + $delete)->assertSessionHasNoErrors();
    $this->post($confirm, ($this->zoneReview)())->assertSessionHasNoErrors();
    expect(($this->view)()['zones'])->toBe([])->and($this->table->fresh()->zone_id)->toBeNull()
        ->and($this->table->fresh()->is_active)->toBeFalse()->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('keeps an explicitly queued unassignment separate from later moves and table availability', function () {
    $patio = ($this->addZone)('Patio');
    $garden = ($this->addZone)('Garden');
    ($this->moveTable)($patio);
    ($this->moveTable)(null, 'cutoff');
    $this->post("$this->move/draft", ($this->review)() + ['zone' => $garden])->assertSessionHasNoErrors();
    $this->post("$this->move/draft", ($this->review)() + ['zone' => $patio])->assertSessionHasNoErrors();
    expect(($this->view)()['tables'][0])->toMatchArray(['zoneId' => $patio, 'draftZone' => null, 'queuedZone' => ['id' => null, 'valid' => true]]);
    ($this->moveTable)($garden);
    ($this->draft)(false);
    ($this->queue)($this->table);
    expect($this->table->fresh()->zone_id)->toBe($garden);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['tables'][0])->toMatchArray(['zoneId' => null, 'queuedZone' => null, 'active' => false, 'zoneChangedAt' => $view['periodStartedAt']])
        ->and($view['zones'])->toHaveCount(2);
});

it('blocks the entire cutoff when a queued table or its new zone is removed and allows a fresh review after repair', function (string $removed) {
    $zone = ($this->addZone)('Patio', 'cutoff');
    $new = $this->branch->tables()->create(['name' => 'Window']);
    $move = "$this->url/$new->id/zone";
    $this->post("$move/draft", ($this->review)() + compact('zone'))->assertSessionHasErrors('zone');
    ($this->queue)($new);
    $this->post("$move/draft", ($this->review)() + compact('zone'))->assertSessionHasNoErrors();
    $this->post("$move/confirm", ($this->zoneReview)())->assertSessionHasErrors('revision');
    $this->post("$move/confirm", ($this->zoneReview)('cutoff'))->assertSessionHasNoErrors();
    ($this->saveName)('Window 2');
    ($this->confirmName)('cutoff');
    $old = ($this->cutoff)();
    if ($removed === 'zone') {
        $this->delete("$this->zones/$zone/queue", ($this->zoneReview)())->assertSessionHasNoErrors();
        $this->delete("$this->zones/$zone/draft", ($this->zoneReview)())->assertSessionHasErrors('revision');
    } else {
        $this->delete("$this->url/$new->id/queue", ($this->reviewTable)($new))->assertSessionHasNoErrors();
    }
    expect(($this->view)()['tables'][1]['queuedZone']['valid'])->toBeFalse();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    $this->assertDatabaseEmpty('branch_resource_periods');
    expect($new->fresh()->zone_id)->toBeNull()->and($this->table->fresh()->name)->toBe('Terrace');
    if ($removed === 'zone') {
        $this->post("$this->zones/$zone/confirm", ($this->zoneReview)('cutoff'))->assertSessionHasNoErrors();
    } else {
        ($this->queue)($new);
    }
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['tables'][1])->toMatchArray(['zoneId' => $zone, 'active' => true, 'zoneChangedAt' => $view['periodStartedAt']])
        ->and($view['zones'][0]['appliedAt'])->toBe($view['periodStartedAt'])->and($this->table->fresh()->name)->toBe('Window 2');
})->with(['zone', 'table']);

it('moves the last table out before deleting its zone and preserves newer drafts and previous membership', function () {
    $this->branch->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    $old = ($this->addZone)('Terrace');
    $next = ($this->addZone)('Garden', 'cutoff');
    ($this->moveTable)($old);
    ($this->moveTable)($next, 'cutoff');
    $this->post("$this->zones/draft", ($this->review)() + ['zone' => $old, 'delete' => true])->assertSessionHasNoErrors();
    $this->post("$this->zones/$old/confirm", ($this->zoneReview)())->assertSessionHasErrors('revision');
    $this->post("$this->zones/$old/confirm", ($this->zoneReview)('cutoff'))->assertSessionHasNoErrors();
    $this->delete("$this->move/queue", ($this->zoneReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->post("$this->move/confirm", ($this->zoneReview)('cutoff'))->assertSessionHasNoErrors();
    $review = ($this->cutoff)();
    $this->post("$this->zones/draft", ($this->review)() + ['zone' => $next, 'name' => 'Orchard'])->assertSessionHasNoErrors();
    $this->post("$this->move/draft", ($this->review)() + ['zone' => null])->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $review)->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $review)->assertSessionHasErrors('revision');
    $view = ($this->view)();
    expect($view['state'])->toBe('suspended')->and($view['zones'])->toHaveCount(1)
        ->and($view['zones'][0])->toMatchArray(['id' => $next, 'name' => 'Garden', 'draft' => ['name' => 'Orchard']])
        ->and($view['tables'][0])->toMatchArray(['zoneId' => $next, 'active' => true, 'draftZone' => ['id' => null, 'valid' => true]]);
    $previous = DB::table('branch_resource_periods')->sole();
    expect(json_decode($previous->physical_zones, true))->toHaveCount(1)
        ->and(json_decode($previous->physical_zones, true)[0])->toMatchArray(['id' => $old, 'name' => 'Terrace'])
        ->and(json_decode($previous->tables, true)[0]['zone_id'])->toBe($old);
});

it('renames an applied table only on fresh confirmation without advancing the period or changing its queued status', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    $cutoff = ($this->cutoff)();
    ($this->saveName)(' Patio ');
    $row = ($this->view)()['tables'][0];
    expect($row)->toMatchArray(['name' => 'Terrace', 'draftName' => 'Patio', 'queuedName' => null, 'renamedAt' => null]);
    $url = "$this->tableName/confirm";
    $review = ($this->reviewTable)($this->table);
    $this->post($url, $review)->assertSessionHasErrors('timing');
    $this->post($url, ['revision' => $row['revision'], 'timing' => 'now'])->assertSessionHasErrors('confirmed');
    ($this->saveName)('0');
    $this->post($url, $review + ['timing' => 'now'])->assertSessionHasErrors('revision');
    expect($this->table->fresh()->name)->toBe('Terrace');
    $latest = ($this->reviewTable)($this->table) + ['timing' => 'now'];
    $this->post($url, $latest + ['name' => 'Not reviewed', 'active' => false])->assertSessionHasNoErrors();
    $this->post($url, $latest)->assertSessionHasErrors('revision');
    $this->post($this->cutoffUrl, $cutoff)->assertSessionHasErrors('revision');
    $view = ($this->view)();
    expect($view['tables'][0])->toMatchArray(['name' => '0', 'draftName' => null, 'active' => true, 'queuedActive' => false, 'appliedAt' => $row['appliedAt']])
        ->and($view['tables'][0]['renamedAt'])->toContain('America/Monterrey')
        ->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('keeps a later name draft out of the reviewed cutoff and records the previous table identity', function () {
    ($this->saveName)('Window 1');
    ($this->confirmName)('cutoff');
    ($this->draft)(false);
    $nameOnly = ($this->cutoff)();
    ($this->saveName)('Window 2');
    $this->post($this->cutoffUrl, $nameOnly)->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['tables'][0])->toMatchArray(['name' => 'Window 1', 'queuedName' => null, 'draftName' => 'Window 2', 'active' => true,
        'draftActive' => false, 'renamedAt' => $view['periodStartedAt']])
        ->and($this->table->fresh()->applied_at->equalTo($this->period))->toBeTrue();
    ($this->queue)($this->table);
    ($this->confirmName)('cutoff');
    $both = ($this->cutoff)();
    $this->post($this->cutoffUrl, $both)->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $both)->assertSessionHasErrors('revision');
    $view = ($this->view)();
    expect($view['tables'][0])->toMatchArray(['name' => 'Window 2', 'queuedName' => null, 'active' => false, 'queuedActive' => null,
        'renamedAt' => $view['periodStartedAt'], 'appliedAt' => $view['periodStartedAt']]);
    $history = DB::table('branch_resource_periods')->orderBy('id')->pluck('tables');
    expect($history)->toHaveCount(2)->and(json_decode($history[0], true)[0]['name'])->toBe('Terrace')
        ->and(json_decode($history[1], true)[0])->toMatchArray(['name' => 'Window 1', 'is_active' => true]);
    $this->assertDatabaseCount('branch_readiness_notices', 1);
});

it('preserves an independently queued name until the owner explicitly replaces or removes it', function () {
    $this->branch->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    $this->table->forceFill(['is_active' => false])->save();
    ($this->saveName)('Bar');
    ($this->confirmName)('cutoff');
    $old = ($this->cutoff)();
    ($this->saveName)('Corner');
    ($this->saveName)('Terrace');
    expect(($this->view)()['tables'][0])->toMatchArray(['name' => 'Terrace', 'queuedName' => 'Bar', 'draftName' => null]);
    ($this->saveName)('Window');
    ($this->confirmName)('now');
    expect(($this->view)()['tables'][0])->toMatchArray(['name' => 'Window', 'queuedName' => 'Bar', 'active' => false]);
    ($this->saveName)('Patio');
    ($this->confirmName)('cutoff');
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    $queued = ($this->cutoff)();
    $this->delete("$this->tableName/queue", ($this->reviewTable)($this->table))->assertSessionHasNoErrors();
    expect($this->table->fresh()->draft_name)->toBe('Patio');
    ($this->confirmName)('cutoff');
    $this->post($this->cutoffUrl, $queued)->assertSessionHasErrors('revision');
    $remove = ($this->reviewTable)($this->table);
    ($this->saveName)('Later');
    $this->delete("$this->tableName/queue", $remove)->assertSessionHasErrors('revision');
    $this->delete("$this->tableName/queue", ($this->reviewTable)($this->table))->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view)->toMatchArray(['state' => 'suspended', 'cutoffRevision' => null])
        ->and($view['tables'][0])->toMatchArray(['name' => 'Window', 'draftName' => 'Later', 'queuedName' => null, 'active' => false]);
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('reserves current, draft and queued table names only in their own branch', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $other = $east->tables()->create(['name' => 'Patio']);
    $counter = $this->branch->tables()->create(['name' => 'Counter'])->forceFill(['applied_at' => $this->period]);
    $counter->save();
    ($this->saveName)('Patio');
    ($this->confirmName)('cutoff');
    ($this->saveName)('12');
    $review = ($this->review)();
    foreach (['Terrace', ' Patio ', '12'] as $name) {
        $this->post("$this->url/draft", $review + compact('name'))->assertSessionHasErrors('name');
        $this->post("$this->url/draft", $review + compact('name') + ['draft' => $counter->id])->assertSessionHasErrors('name');
    }
    $this->post("$this->url/draft", $review + ['name' => 'Changed', 'draft' => $other->id])->assertNotFound();
    $this->post("$this->url/$other->id/name/confirm", ($this->reviewTable)($this->table) + ['timing' => 'now'])->assertNotFound();
    $this->post("$this->url/$counter->id/name/confirm", ($this->reviewTable)($this->table) + ['timing' => 'now'])->assertSessionHasErrors('revision');
    expect($other->fresh()->name)->toBe('Patio')->and($counter->fresh()->draft_name)->toBeNull();
});

it('rejects a conflicting name before applying any part of a mixed cutoff', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    ($this->saveName)('Bar');
    $this->branch->tables()->create(['name' => 'Bar']);
    $this->post("$this->tableName/confirm", ($this->reviewTable)($this->table) + ['timing' => 'now'])->assertSessionHasErrors('revision');
    $this->table->forceFill(['draft_name' => null, 'queued_name' => 'Bar'])->save();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    expect($this->table->fresh()->name)->toBe('Terrace')->and($this->table->fresh()->is_active)->toBeTrue()
        ->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('applies a new or reactivated area with its product, preserves later drafts and records the previous assignment on removal', function (bool $reactivation) {
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    if ($reactivation) {
        $bar->forceFill(['effective' => ['name' => 'Bar', 'active' => false], 'applied_at' => $this->period])->save();
    }
    $this->post("$this->assignments/draft", ($this->review)() + ['product' => $this->product->id, 'area' => $bar->id])->assertSessionHasErrors('area');
    $this->post("$this->areas/$bar->id/queue", ($this->areaReview)())->assertSessionHasNoErrors();
    $areaOnly = ($this->cutoff)();
    ($this->saveAssignment)($bar->id);
    $assignment = $this->branch->areaAssignments()->sole();
    $url = "$this->assignments/$assignment->id/queue";
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $areaOnly)->assertSessionHasErrors('revision');
    expect($assignment->fresh()->area_id)->toBeNull();
    $other = $this->branch->workAreas()->make()->forceFill(['effective' => ['name' => 'Kitchen', 'active' => true], 'applied_at' => $this->period]);
    $other->save();
    $both = ($this->cutoff)();
    ($this->saveAssignment)($other->id);
    $this->post($this->cutoffUrl, $both)->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['areaAssignments'][0])->toMatchArray(['areaId' => $bar->id, 'queued' => null,
        'draft' => ['areaId' => $other->id, 'valid' => true], 'appliedAt' => $view['periodStartedAt']])
        ->and($view['workAreas'][0]['appliedAt'])->toBe($view['periodStartedAt'])
        ->and($bar->fresh()->effective['active'])->toBeTrue();
    $this->post($this->cutoffUrl, $both)->assertSessionHasErrors('revision');
    ($this->saveAssignment)(null);
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    expect(($this->view)()['areaAssignments'][0])->toMatchArray(['areaId' => $bar->id, 'queued' => ['areaId' => null, 'valid' => true]]);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $periods = DB::table('branch_resource_periods')->orderBy('id')->get();
    expect($periods)->toHaveCount(2)->and(json_decode($periods[0]->product_assignments, true))->toBe([])
        ->and(json_decode($periods[1]->product_assignments, true))->toBe([[
            'product_id' => $this->product->id, 'area_id' => $bar->id, 'applied_at' => $bar->fresh()->applied_at->toJSON(),
        ]])->and($assignment->fresh()->area_id)->toBeNull()->and(($this->view)()['cutoffRevision'])->toBeNull();
})->with(['new area' => false, 'reactivated area' => true]);

it('blocks every queued change until an assignment that lost its target is repaired', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    $areaUrl = "$this->areas/$bar->id/queue";
    $this->post($areaUrl, ($this->areaReview)())->assertSessionHasNoErrors();
    ($this->saveAssignment)($bar->id);
    $assignment = $this->branch->areaAssignments()->sole();
    $url = "$this->assignments/$assignment->id/queue";
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $old = ($this->cutoff)();
    $this->delete($areaUrl, ($this->areaReview)())->assertSessionHasNoErrors();
    expect(($this->view)()['areaAssignments'][0]['queued']['valid'])->toBeFalse();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue()->and($assignment->fresh()->area_id)->toBeNull()
        ->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
    $this->delete($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($url, ($this->assignmentReview)())->assertSessionHasErrors('revision');
    $this->post($areaUrl, ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($this->table->fresh()->is_active)->toBeFalse()->and($assignment->fresh()->area_id)->toBe($bar->id);
    $this->assertDatabaseCount('branch_resource_periods', 1);
});

it('retains current assignments to deactivated areas without allowing new ones or changing publication or readiness', function () {
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    $this->post("$this->areas/$bar->id/queue", ($this->areaReview)())->assertSessionHasNoErrors();
    ($this->saveAssignment)($bar->id);
    $assignment = $this->branch->areaAssignments()->sole();
    $this->post("$this->assignments/$assignment->id/queue", ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    ($this->saveArea)('Bar', false, $bar->id);
    $this->post("$this->areas/$bar->id/queue", ($this->areaReview)())->assertSessionHasNoErrors();
    $new = $this->restaurant->products()->create(['name' => 'Cake']);
    $this->post("$this->assignments/draft", ($this->review)() + ['product' => $new->id, 'area' => $bar->id])->assertSessionHasErrors('area');
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['areaAssignments'])->toHaveCount(1)->and($view['areaAssignments'][0]['areaId'])->toBe($bar->id)
        ->and($view['workAreas'][0]['effective']['active'])->toBeFalse()->and($view['blockers'])->toBe([]);
    $this->get('/parrilla/menu/centro')->assertSee('Tea')->assertDontSee('Cake');
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('requires fresh product and assignment reviews to replace a queued change during suspension', function () {
    $this->branch->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    foreach (['Bar', 'Kitchen', 'Bakery'] as $name) {
        $this->branch->workAreas()->make()->forceFill(['effective' => ['name' => $name, 'active' => true], 'applied_at' => $this->period])->save();
    }
    [$bar, $kitchen, $bakery] = $this->branch->workAreas()->get();
    ($this->saveAssignment)($bar->id);
    $assignment = $this->branch->areaAssignments()->sole();
    $url = "$this->assignments/$assignment->id/queue";
    $old = ($this->assignmentReview)();
    $this->post($url, ['revision' => $old['revision']])->assertSessionHasErrors('confirmed');
    $this->product->update(['name' => 'Iced tea']);
    $this->post($url, $old)->assertSessionHasErrors('revision');
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $first = ($this->cutoff)();
    ($this->saveAssignment)($kitchen->id);
    $replace = ($this->assignmentReview)();
    ($this->saveAssignment)($bakery->id);
    $this->post($url, $replace)->assertSessionHasErrors('revision');
    expect($assignment->fresh()->queued_area_id)->toBe($bar->id);
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $first)->assertSessionHasErrors('revision');
    $second = ($this->cutoff)();
    $this->product->update(['name' => 'Green tea']);
    $this->post($this->cutoffUrl, $second)->assertSessionHasErrors('revision');
    ($this->saveAssignment)($kitchen->id);
    $this->delete($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    expect($assignment->fresh()->draft_area_id)->toBe($kitchen->id)->and(($this->view)()['cutoffRevision'])->toBeNull();
    $this->post($url, ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($assignment->fresh()->area_id)->toBe($kitchen->id)->and(($this->view)()['state'])->toBe('suspended');
});

it('keeps the same product independent across branches and rejects foreign products, targets and reviews', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $east->forceFill(['is_active' => true, 'resource_period_started_at' => $this->period])->save();
    foreach ([$east, $this->branch] as $branch) {
        $branch->workAreas()->make()->forceFill(['effective' => ['name' => 'Bar', 'active' => true], 'applied_at' => $this->period])->save();
    }
    $outside = app(CreateTeam::class)->handle($this->owner, 'Other')->products()->create(['name' => 'Coffee']);
    $bar = $this->branch->workAreas()->sole();
    $other = $east->workAreas()->sole();
    expect($this->get($this->index)->inertiaProps('products'))->toBe([['id' => $this->product->id, 'name' => 'Tea']]);
    $this->post("$this->assignments/draft", ($this->review)() + ['product' => $outside->id, 'area' => $bar->id])->assertNotFound();
    $data = ['product' => $this->product->id, 'area' => $other->id];
    $this->post("$this->assignments/draft", ($this->review)() + $data)->assertSessionHasErrors('area');
    $eastUrl = "$this->index/branches/east/area-assignments";
    $this->post("$eastUrl/draft", ($this->review)() + $data)->assertSessionHasNoErrors();
    $row = ($this->view)('east')['areaAssignments'][0];
    $review = ['revision' => $row['revision'], 'confirmed' => true];
    $this->post("$this->assignments/{$row['id']}/queue", $review)->assertNotFound();
    $this->post("$eastUrl/{$row['id']}/queue", $review)->assertSessionHasNoErrors();
    ($this->saveAssignment)($bar->id);
    $assignment = $this->branch->areaAssignments()->sole();
    $this->post("$this->assignments/$assignment->id/queue", ($this->assignmentReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($assignment->fresh()->area_id)->toBe($bar->id)->and($east->areaAssignments()->sole()->queued_area_id)->toBe($other->id)
        ->and($east->areaAssignments()->sole()->area_id)->toBeNull();
});

it('applies the reviewed work area and table together without including a later draft for the same area', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    $tableOnly = ($this->cutoff)();
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    $this->post("$this->areas/$bar->id/queue", ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $tableOnly)->assertSessionHasErrors('revision');
    expect($bar->fresh()->effective)->toBeNull()->and($this->table->fresh()->is_active)->toBeTrue();
    $both = ($this->cutoff)();
    ($this->saveArea)('Patio bar', false, $bar->id);
    $this->post($this->cutoffUrl, $both)->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['workAreas'][0])->toMatchArray([
        'effective' => ['name' => 'Bar', 'active' => true], 'queued' => null,
        'draft' => ['name' => 'Patio bar', 'active' => false], 'appliedAt' => $view['periodStartedAt'],
    ])->and($view['tables'][0]['active'])->toBeFalse()->and($view['blockers'])->toBe(['table']);
    $this->assertDatabaseCount('branch_readiness_notices', 1);
    $this->post($this->cutoffUrl, $both)->assertSessionHasErrors('revision');
    $this->assertDatabaseCount('branch_resource_periods', 1);
    $this->post("$this->areas/$bar->id/queue", ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($bar->fresh()->effective)->toBe(['name' => 'Patio bar', 'active' => false]);
    $periods = DB::table('branch_resource_periods')->orderBy('id')->get();
    expect(json_decode($periods[0]->work_areas, true))->toBe([])
        ->and(json_decode($periods[1]->work_areas, true))->toBe([[
            'id' => $bar->id, 'effective' => ['name' => 'Bar', 'active' => true],
            'applied_at' => $this->table->fresh()->applied_at->toJSON(),
        ]]);
    $this->assertDatabaseCount('branch_readiness_notices', 1);
});

it('requires fresh review to replace a queued area and preserves the newer draft when unqueueing', function () {
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    $url = "$this->areas/$bar->id/queue";
    $stale = ($this->areaReview)();
    $this->post($url, ['revision' => $stale['revision']])->assertSessionHasErrors('confirmed');
    ($this->saveArea)('Kitchen', true, $bar->id);
    $this->post($url, $stale)->assertSessionHasErrors('revision');
    $this->post($url, ($this->areaReview)())->assertSessionHasNoErrors();
    $old = ($this->cutoff)();
    ($this->saveArea)('Cold kitchen', true, $bar->id);
    $this->post($url, ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    expect($bar->fresh()->queued['name'])->toBe('Cold kitchen');
    $cutoff = ($this->cutoff)();
    $this->delete($url, ($this->areaReview)())->assertSessionHasNoErrors();
    expect($bar->fresh()->draft['name'])->toBe('Cold kitchen');
    $this->post($url, ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, $cutoff)->assertSessionHasErrors('revision');
    ($this->saveArea)('Hot kitchen', false, $bar->id);
    $this->delete($url, ($this->areaReview)())->assertSessionHasNoErrors();
    expect(($this->view)()['workAreas'][0])->toMatchArray(['effective' => null, 'queued' => null, 'draft' => ['name' => 'Hot kitchen', 'active' => false]]);
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('clears only the draft when the owner returns to the current area settings during suspension', function () {
    $this->branch->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    $url = "$this->areas/$bar->id/queue";
    $this->post($url, ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    ($this->saveArea)('Bar', false, $bar->id);
    $this->post($url, ($this->areaReview)())->assertSessionHasNoErrors();
    ($this->saveArea)('Drinks', true, $bar->id);
    ($this->saveArea)('Bar', true, $bar->id);
    expect(($this->view)()['workAreas'][0])->toMatchArray(['effective' => ['name' => 'Bar', 'active' => true], 'queued' => ['name' => 'Bar', 'active' => false], 'draft' => null]);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect(($this->view)()['state'])->toBe('suspended')->and($bar->fresh()->effective['active'])->toBeFalse();
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('rejects the entire resource cutoff if the queued work area has lost its name', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    ($this->saveArea)('Bar', true);
    $bar = $this->branch->workAreas()->sole();
    $bar->forceFill(['queued' => ['name' => '', 'active' => true], 'draft' => null])->save();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue()->and($bar->fresh()->effective)->toBeNull();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('keeps work area drafts and reviews local even when two branches use the same name', function () {
    ($this->saveArea)('Bar', true);
    $east = $this->restaurant->createPendingBranch('east');
    $east->forceFill(['is_active' => true, 'resource_period_started_at' => $this->period])->save();
    $other = $east->workAreas()->make();
    $other->saveDraft($east, 'Bar', true);
    $this->post("$this->areas/draft", ($this->review)() + ['work_area' => $other->id, 'name' => 'Changed', 'active' => false])->assertNotFound();
    $this->post("$this->areas/$other->id/queue", ($this->areaReview)())->assertNotFound();
    $bar = $this->branch->workAreas()->sole();
    $this->post("$this->areas/$bar->id/queue", ($this->areaReview)())->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($other->fresh()->effective)->toBeNull()->and($other->fresh()->draft['name'])->toBe('Bar')
        ->and($bar->fresh()->effective['name'])->toBe('Bar');
});

it('applies every reviewed change together and leaves later drafts and the previous period intact', function () {
    ($this->draft)(false);
    expect(($this->view)()['tables'][0])->toMatchArray(['active' => true, 'draftActive' => false, 'queuedActive' => null]);
    expect(($this->view)()['cutoffRevision'])->toBeNull();
    ($this->queue)($this->table);
    $first = ($this->cutoff)();
    $this->post("$this->url/draft", ($this->review)() + ['name' => 'Window'])->assertSessionHasNoErrors();
    $window = $this->branch->tables()->where('name', 'Window')->sole();
    ($this->queue)($window);
    $this->post($this->cutoffUrl, $first)->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue()->and($window->fresh()->applied_at)->toBeNull()
        ->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');

    $both = ($this->cutoff)();
    $this->post("$this->url/draft", ($this->review)() + ['name' => 'Later'])->assertSessionHasNoErrors();
    $this->post($this->cutoffUrl, ['revision' => $both['revision']])->assertSessionHasErrors('confirmed');
    $this->post($this->cutoffUrl, $both)->assertSessionHasNoErrors();
    $view = ($this->view)();
    expect($view['tables'][0])->toMatchArray(['active' => false, 'draftActive' => null, 'queuedActive' => null])
        ->and($view['tables'][1])->toMatchArray(['active' => true, 'draftActive' => null, 'queuedActive' => null])
        ->and($view['tables'][2])->toMatchArray(['name' => 'Later', 'appliedAt' => null, 'draftActive' => true, 'queuedActive' => null])
        ->and($view['tables'][1]['appliedAt'])->toBe($view['periodStartedAt'])->toContain('America/Monterrey')
        ->and($view['blockers'])->toBe([])->and($view['cutoffRevision'])->toBeNull();
    $previous = DB::table('branch_resource_periods')->sole();
    $previousTables = json_decode($previous->tables, true, flags: JSON_THROW_ON_ERROR);
    expect($previous->started_at)->toBe($this->period->toDateTimeString())
        ->and($previous->ended_at)->toBe($this->branch->fresh()->resource_period_started_at->toDateTimeString())
        ->and($previousTables)->toHaveCount(1)->and($previousTables[0])->toMatchArray(['name' => 'Terrace', 'is_active' => true]);
    $this->post($this->cutoffUrl, $both)->assertSessionHasErrors('revision');
    $this->assertDatabaseCount('branch_resource_periods', 1);
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('warns only when the last active table actually goes inactive and clears the warning at a later cutoff', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    expect(($this->view)()['blockers'])->toBe([]);
    $this->assertDatabaseEmpty('branch_readiness_notices');
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect(($this->view)())->toMatchArray(['state' => 'active', 'tableService' => true, 'takeaway' => true, 'blockers' => ['table']]);
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getTextBody())->toContain('active table', '/centro');
    ($this->draft)(true);
    ($this->queue)($this->table);
    expect(($this->view)()['blockers'])->toBe(['table']);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect(($this->view)()['blockers'])->toBe([]);
    $this->assertDatabaseCount('branch_readiness_notices', 1);
    $this->assertDatabaseCount('branch_resource_periods', 2);
});

it('keeps takeaway ready without notifying the owner when its last table goes inactive', function () {
    $this->branch->forceFill(['table_service' => false])->save();
    ($this->draft)(false);
    ($this->queue)($this->table);
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($this->table->fresh()->is_active)->toBeFalse()->and(($this->view)()['blockers'])->toBe([]);
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('rejects the entire cutoff when one queued table no longer represents a valid change', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    $window = $this->branch->tables()->create(['name' => 'Window']);
    ($this->queue)($window);
    $window->forceFill(['queued_active' => false])->save();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue()->and($this->table->fresh()->queued_active)->toBeFalse()
        ->and($window->fresh()->applied_at)->toBeNull()->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('restores a removed change as a draft without reviving its old cutoff review', function () {
    ($this->draft)(false);
    $draft = ($this->reviewTable)($this->table);
    $url = "$this->url/{$this->table->id}";
    $this->post("$url/queue", ['revision' => $draft['revision']])->assertSessionHasErrors('confirmed');
    ($this->queue)($this->table);
    $old = ($this->cutoff)();
    $this->post("$url/queue", $draft)->assertSessionHasErrors('revision');
    $this->put("$url/availability", ($this->reviewTable)($this->table) + ['active' => true])->assertForbidden();
    $this->delete("$url/queue", ($this->reviewTable)($this->table))->assertSessionHasNoErrors();
    expect(($this->view)()['tables'][0])->toMatchArray(['active' => true, 'draftActive' => false, 'queuedActive' => null]);
    ($this->draft)(true);
    expect(($this->view)()['tables'][0]['draftActive'])->toBeNull();
    ($this->draft)(false);
    ($this->queue)($this->table);
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('keeps table reviews and queued changes local to the selected branch and table', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $east->forceFill(['is_active' => true, 'resource_period_started_at' => $this->period])->save();
    $other = $east->tables()->create(['name' => 'Terrace']);
    $this->put("$this->url/$other->id/capacity", ($this->reviewTable)($other, 'east') + ['capacity' => 5])->assertNotFound();
    $this->post("$this->url/$other->id/capacity/confirm", ($this->reviewTable)($other, 'east'))->assertNotFound();
    $this->delete("$this->url/$other->id/capacity/queue", ($this->reviewTable)($other, 'east'))->assertNotFound();
    $this->post("$this->url/$other->id/queue", ($this->reviewTable)($other, 'east'))->assertNotFound();
    $eastUrl = "$this->index/branches/east/tables";
    $this->post("$eastUrl/$other->id/queue", ($this->reviewTable)($other, 'east'))->assertSessionHasNoErrors();
    $this->post("$eastUrl/draft", ($this->review)() + ['draft' => $other->id, 'name' => 'Changed'])->assertNotFound();
    ($this->draft)(false);
    $draft = $this->branch->tables()->create(['name' => 'Window']);
    $this->post("$this->url/$draft->id/queue", ($this->reviewTable)($this->table))->assertSessionHasErrors('revision');
    ($this->queue)($this->table);
    $review = ($this->cutoff)();
    $this->post("$this->index/branches/east/resource-cutoff", $review)->assertSessionHasErrors('revision');
    $this->post($this->cutoffUrl, $review)->assertSessionHasNoErrors();
    expect($other->fresh()->queued_active)->toBeTrue()->and($other->fresh()->applied_at)->toBeNull()
        ->and($east->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
});

it('keeps the reviewed queue separate from reactivation and never reopens a suspended branch at a cutoff', function () {
    $suspend = fn () => $this->post("$this->index/branches/centro/suspend", ['revision' => ($this->view)()['suspensionRevision'], 'confirmed' => true])->assertSessionHasNoErrors();
    ($this->saveCapacity)(4);
    ($this->queueCapacity)();
    $suspend();
    expect($this->table->fresh()->queued_capacity)->toBe(['people' => 4]);
    ($this->draft)(false);
    ($this->queue)($this->table);
    $old = ($this->cutoff)();
    $this->post("$this->index/branches/centro/activate", ['revision' => ($this->view)()['activationRevision'], 'confirmed' => true])->assertSessionHasNoErrors();
    expect($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    expect($this->table->fresh()->queued_capacity)->toBe(['people' => 4])->and($this->table->fresh()->capacity)->toBeNull();
    expect($this->table->fresh()->queued_active)->toBeFalse()->and($this->table->fresh()->is_active)->toBeTrue();
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    $suspend();
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($this->branch->fresh()->state())->toBe(BranchState::Suspended)->and(($this->view)()['activationRevision'])->toBeNull();
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('keeps the resource period and queue across reopening but requires a fresh cutoff review', function () {
    $this->restaurant->createPendingBranch('west');
    $this->put("$this->index/branches/west/headquarters", ($this->review)())->assertSessionHasNoErrors();
    ($this->saveCapacity)(4);
    ($this->queueCapacity)();
    $this->post("$this->index/branches/centro/suspend", ['revision' => ($this->view)()['suspensionRevision'], 'confirmed' => true])->assertSessionHasNoErrors();
    $old = ($this->cutoff)();
    $this->closeBranch($this->restaurant, $this->branch);
    $this->reopenBranch($this->restaurant, $this->branch);
    $this->post($this->cutoffUrl, $old)->assertSessionHasErrors('revision');
    expect($this->branch->refresh()->resource_period_started_at->equalTo($this->period))->toBeTrue()
        ->and($this->table->fresh()->queued_capacity)->toBe(['people' => 4])->and($this->table->fresh()->capacity)->toBeNull();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->post($this->cutoffUrl, ($this->cutoff)())->assertSessionHasNoErrors();
    expect($this->table->fresh()->capacity)->toBe(4)->and($this->branch->fresh()->state())->toBe(BranchState::Suspended);
});

it('leaves the complete queue untouched if :dataset before cutoff confirmation', function (string $change) {
    ($this->saveCapacity)(4);
    ($this->queueCapacity)();
    ($this->draft)(false);
    ($this->queue)($this->table);
    $review = ($this->cutoff)();
    match ($change) {
        'ownership changes' => $this->restaurant->update(['owner_id' => User::factory()->create()->id]),
        'the owner loses verification' => $this->owner->forceFill(['email_verified_at' => null])->save(),
        'employment ends' => $this->restaurant->memberships()->update(['status' => 'inactive']),
        'the branch closes' => $this->branch->forceFill(['closed_at' => now()])->save(),
        'the restaurant withdraws' => $this->restaurant->update(['withdrawn_at' => now()]),
    };
    $this->post($this->cutoffUrl, $review)->assertForbidden();
    expect($this->table->fresh()->queued_capacity)->toBe(['people' => 4])->and($this->table->fresh()->capacity)->toBeNull();
    expect($this->table->fresh()->queued_active)->toBeFalse()->and($this->table->fresh()->is_active)->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
})->with(['ownership changes', 'the owner loses verification', 'employment ends', 'the branch closes', 'the restaurant withdraws']);
