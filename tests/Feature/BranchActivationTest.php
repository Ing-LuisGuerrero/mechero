<?php

use App\Actions\Teams\CreateTeam;
use App\Enums\BranchState;
use App\Enums\EmploymentStatus;
use App\Models\Branch;
use App\Models\User;
use App\Services\BranchActivation;
use App\Services\EffectivePermissions;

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
    $this->index = '/parrilla/establishment';
    $this->url = "$this->index/branches/centro";
    $this->dashboardAs($this->owner, $this->restaurant)->from($this->index);
    $this->review = fn () => ['revision' => $this->get($this->index)->assertOk()->inertiaProps('revision')];
    $this->readiness = fn () => $this->get($this->index)->assertOk()->inertiaProps('branches.0');
    $this->confirm = fn () => ['revision' => ($this->readiness)()['activationRevision'], 'confirmed' => true];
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
    $this->post("$this->url/tables/draft", ($this->review)() + ['name' => 'After launch'])->assertForbidden();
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
        'menu' => $this->product->unpublish(),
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
    $this->product->unpublish();
    $this->put("$this->url/location", $settings + ['time_zone' => 'America/Monterrey', 'city' => 'San Pedro'])->assertSessionHasNoErrors();
    expect(($this->readiness)()['blockers'])->toBe(['menu'])->and($this->branch->fresh()->location['city'])->toBe('San Pedro');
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
