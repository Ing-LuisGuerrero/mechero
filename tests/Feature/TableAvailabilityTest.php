<?php

use App\Actions\Teams\CreateTeam;
use App\Enums\BranchState;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\User;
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
    $this->post("$this->url/cutoff", $first)->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue()->and($window->fresh()->applied_at)->toBeNull()
        ->and($this->branch->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');

    $both = ($this->cutoff)();
    $this->post("$this->url/draft", ($this->review)() + ['name' => 'Later'])->assertSessionHasNoErrors();
    $this->post("$this->url/cutoff", ['revision' => $both['revision']])->assertSessionHasErrors('confirmed');
    $this->post("$this->url/cutoff", $both)->assertSessionHasNoErrors();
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
    $this->post("$this->url/cutoff", $both)->assertSessionHasErrors('revision');
    $this->assertDatabaseCount('branch_resource_periods', 1);
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('warns only when the last active table actually goes inactive and clears the warning at a later cutoff', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    expect(($this->view)()['blockers'])->toBe([]);
    $this->assertDatabaseEmpty('branch_readiness_notices');
    $this->post("$this->url/cutoff", ($this->cutoff)())->assertSessionHasNoErrors();
    expect(($this->view)())->toMatchArray(['state' => 'active', 'tableService' => true, 'takeaway' => true, 'blockers' => ['table']]);
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getTextBody())->toContain('active table', '/centro');
    ($this->draft)(true);
    ($this->queue)($this->table);
    expect(($this->view)()['blockers'])->toBe(['table']);
    $this->post("$this->url/cutoff", ($this->cutoff)())->assertSessionHasNoErrors();
    expect(($this->view)()['blockers'])->toBe([]);
    $this->assertDatabaseCount('branch_readiness_notices', 1);
    $this->assertDatabaseCount('branch_resource_periods', 2);
});

it('keeps takeaway ready without notifying the owner when its last table goes inactive', function () {
    $this->branch->forceFill(['table_service' => false])->save();
    ($this->draft)(false);
    ($this->queue)($this->table);
    $this->post("$this->url/cutoff", ($this->cutoff)())->assertSessionHasNoErrors();
    expect($this->table->fresh()->is_active)->toBeFalse()->and(($this->view)()['blockers'])->toBe([]);
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('rejects the entire cutoff when one queued table no longer represents a valid change', function () {
    ($this->draft)(false);
    ($this->queue)($this->table);
    $window = $this->branch->tables()->create(['name' => 'Window']);
    ($this->queue)($window);
    $window->forceFill(['queued_active' => false])->save();
    $this->post("$this->url/cutoff", ($this->cutoff)())->assertSessionHasErrors('revision');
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
    $this->post("$this->url/cutoff", $old)->assertSessionHasErrors('revision');
    expect($this->table->fresh()->is_active)->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
});

it('keeps table reviews and queued changes local to the selected branch and table', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $east->forceFill(['is_active' => true, 'resource_period_started_at' => $this->period])->save();
    $other = $east->tables()->create(['name' => 'Terrace']);
    $this->post("$this->url/$other->id/queue", ($this->reviewTable)($other, 'east'))->assertNotFound();
    $eastUrl = "$this->index/branches/east/tables";
    $this->post("$eastUrl/$other->id/queue", ($this->reviewTable)($other, 'east'))->assertSessionHasNoErrors();
    $this->post("$eastUrl/draft", ($this->review)() + ['draft' => $other->id, 'name' => 'Changed'])->assertNotFound();
    ($this->draft)(false);
    $draft = $this->branch->tables()->create(['name' => 'Window']);
    $this->post("$this->url/$draft->id/queue", ($this->reviewTable)($this->table))->assertSessionHasErrors('revision');
    ($this->queue)($this->table);
    $review = ($this->cutoff)();
    $this->post("$eastUrl/cutoff", $review)->assertSessionHasErrors('revision');
    $this->post("$this->url/cutoff", $review)->assertSessionHasNoErrors();
    expect($other->fresh()->queued_active)->toBeTrue()->and($other->fresh()->applied_at)->toBeNull()
        ->and($east->fresh()->resource_period_started_at->equalTo($this->period))->toBeTrue();
});

it('keeps the reviewed queue separate from reactivation and never reopens a suspended branch at a cutoff', function () {
    $this->branch->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    ($this->draft)(false);
    ($this->queue)($this->table);
    $old = ($this->cutoff)();
    $this->post("$this->index/branches/centro/activate", ['revision' => ($this->view)()['activationRevision'], 'confirmed' => true])->assertSessionHasNoErrors();
    expect($this->table->fresh()->queued_active)->toBeFalse()->and($this->table->fresh()->is_active)->toBeTrue();
    $this->post("$this->url/cutoff", $old)->assertSessionHasErrors('revision');
    $this->branch->fresh()->forceFill(['is_active' => false, 'suspended_at' => now()])->save();
    $this->post("$this->url/cutoff", ($this->cutoff)())->assertSessionHasNoErrors();
    expect($this->branch->fresh()->state())->toBe(BranchState::Suspended)->and(($this->view)()['activationRevision'])->toBeNull();
    $this->assertDatabaseEmpty('branch_readiness_notices');
});

it('leaves the complete queue untouched if :dataset before cutoff confirmation', function (string $change) {
    ($this->draft)(false);
    ($this->queue)($this->table);
    $review = ($this->cutoff)();
    match ($change) {
        'ownership changes' => $this->restaurant->update(['owner_id' => User::factory()->create()->id]),
        'the owner loses verification' => $this->owner->forceFill(['email_verified_at' => null])->save(),
        'employment ends' => $this->restaurant->memberships()->update(['status' => 'inactive']),
        'the branch closes' => $this->branch->forceFill(['permanently_closed_at' => now()])->save(),
        'the restaurant withdraws' => $this->restaurant->update(['withdrawn_at' => now()]),
    };
    $this->post("$this->url/cutoff", $review)->assertForbidden();
    expect($this->table->fresh()->queued_active)->toBeFalse()->and($this->table->fresh()->is_active)->toBeTrue();
    $this->assertDatabaseEmpty('branch_resource_periods');
    $this->assertDatabaseEmpty('branch_readiness_notices');
})->with(['ownership changes', 'the owner loses verification', 'employment ends', 'the branch closes', 'the restaurant withdraws']);
