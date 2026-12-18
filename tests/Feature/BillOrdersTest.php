<?php

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use App\Services\EstablishmentChanges;
use App\Services\PersonalServiceSessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $owner = User::factory()->create();
    $this->team = app(CreateTeam::class)->handle($owner, 'Casa');
    $this->team->forceFill(['currency' => 'MXN'])->save();
    $this->branch = $this->team->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $this->branch->forceFill(['table_service' => true])->save();
    $this->table = $this->branch->tables()->create(['name' => '5']);
    $this->table->forceFill(['applied_at' => now(), 'is_active' => true])->save();
    $category = $this->team->categories()->create(['name' => 'Menu']);
    $this->publish = function ($name, $price = '120') use ($category) {
        $product = $this->team->products()->create(['name' => $name, 'category_id' => $category->id, 'price' => $price, 'currency' => 'MXN']);
        expect($product->publish($product->draftRevision()))->toBe([]);

        return $product->refresh();
    };
    $this->burger = ($this->publish)('Burger');
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($owner->email, 'password');
    $this->withCredentials()->withCookie('__Host-mechero_personal_service', $credential);
    $this->url = "https://localhost/service/{$this->team->slug}/branches/{$this->branch->id}";
    $session = $this->get($this->url)->assertOk()->inertiaProps('session');
    $this->withSession(['_token' => 'csrf'])->withHeaders(['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => 'csrf', 'X-Service-Session' => $session]);
    $this->seat = fn ($table) => $this->postJson($this->url.'/bills', ['table' => $table->id, 'guests' => 2])->assertJsonPath('opened', true)->collect('tables')->firstWhere('id', $table->id)['orderBill'];
    $this->bill = ($this->seat)($this->table);
    $this->order = fn ($action, $data = []) => $this->postJson($this->url.'/orders', $data + ['bill' => $this->bill, 'action' => $action, 'operation' => (string) Str::uuid()]);
    $this->add = fn ($product, $quantity = 1, $note = null) => ($this->order)('add', ['product' => $product->id, 'quantity' => $quantity, 'note' => $note])->assertOk();
    $this->send = fn ($review) => ($this->order)('send', compact('review'))->assertOk();
});

it('replays each item write once without restoring deleted lines or overwriting newer edits', function () {
    $add = ['product' => $this->burger->id, 'quantity' => 2, 'operation' => (string) Str::uuid()];
    ($this->order)('add', ['operation' => null] + $add)->assertUnprocessable();
    $line = ($this->order)('add', $add)->assertOk()->json('draft.0.id');
    ($this->order)('add', $add)->assertJsonCount(1, 'draft')->assertJsonPath('draft.0.id', $line);
    ($this->order)('add', ['quantity' => 4] + $add)->assertConflict();
    ($this->add)($this->burger, 2)->assertJsonCount(2, 'draft');
    $edit = ['line' => $line, 'version' => 1, 'quantity' => 3, 'note' => 'No onion', 'operation' => (string) Str::uuid()];
    ($this->order)('edit', $edit)->assertJsonPath('draft.0.version', 2);
    ($this->order)('edit', $edit)->assertJsonMissingPath('issue')->assertJsonPath('draft.0.version', 2);
    ($this->order)('edit', ['operation' => (string) Str::uuid(), 'version' => 2, 'note' => 'No cheese'] + $edit)->assertOk();
    ($this->order)('edit', $edit)->assertJsonPath('issue', 'conflict')->assertJsonPath('draft.0.note', 'No cheese');
    $remove = ['line' => $line, 'version' => 3, 'operation' => (string) Str::uuid()];
    ($this->order)('remove', $remove)->assertJsonCount(1, 'draft');
    ($this->order)('remove', $remove)->assertJsonMissingPath('issue')->assertJsonCount(1, 'draft');
    ($this->order)('edit', $edit)->assertJsonPath('issue', 'gone');
    ($this->order)('add', $add)->assertJsonCount(1, 'draft');
    $this->assertDatabaseCount('order_operations', 5);
});

it('locks regional currency for :dataset lines until the visit ends even after clearing all catalog prices', function (bool $send) {
    $review = ($this->add)($this->burger)->json('review');
    if ($send) {
        ($this->send)($review)->assertJsonPath('total', '120.00');
    }
    app(EstablishmentChanges::class)->unpublish($this->team, $this->burger);
    $this->burger->refresh()->update(['price' => null]);
    expect($this->burger->currency)->toBeNull();

    $url = route('establishment.index', $this->team);
    $this->dashboardAs($this->team->owner, $this->team)->from($url);
    $settings = $this->get($url)->assertOk();
    $change = ['country' => null, 'currency' => 'USD'];
    $this->put("$url/region", $change + ['revision' => $settings->inertiaProps('revision')])->assertSessionHasErrors('currency');
    expect($settings->inertiaProps('currencyLocked'))->toBeTrue()
        ->and($this->team->fresh()->currency)->toBe('MXN');

    DB::table('bills')->where('id', $this->bill)->update(['visit_ended_at' => now()]);
    $settings = $this->get($url)->assertOk();
    expect($settings->inertiaProps('currencyLocked'))->toBeFalse();
    $this->put("$url/region", $change + ['revision' => $settings->inertiaProps('revision')])->assertSessionHasNoErrors();
    expect($this->team->fresh()->currency)->toBe('USD');
})->with(['unsent' => false, 'submitted' => true]);

it('keeps captured prices and notes through guest changes, publication and a late retry', function () {
    $this->burger->update(['price' => '135']);
    ($this->add)($this->burger, 2, 'No onion')->assertJsonPath('draft.0.unit_price', '120.00')->assertJsonPath('total', '0');
    $this->assertDatabaseEmpty('order_rounds')->assertDatabaseEmpty('preparation_requests');
    $correct = fn (int $previous, int $guests) => $this->postJson($this->url.'/bills', [
        'table' => $this->table->id, 'visit' => $this->bill, 'previous' => $previous, 'guests' => $guests,
    ])->assertOk();
    $before = ($this->order)('view')->json();
    $correct(2, 4)->assertJsonPath('updated', true);
    $correct(2, 4)->assertJsonPath('updated', false);
    ($this->order)('view')->assertExactJson($before);
    $this->burger->publish($this->burger->draftRevision());
    $review = ($this->add)($this->burger)->assertJsonPath('draft.1.unit_price', '135.00')->json('review');
    ($this->send)($review)->assertJsonPath('total', '375.00')->assertJsonCount(0, 'draft');
    $this->burger->update(['price' => '145']);
    $this->burger->publish($this->burger->draftRevision());
    $later = ($this->add)($this->burger)->assertJsonPath('draft.0.unit_price', '145.00')->json('draft');
    $correct(4, 7)->assertJsonPath('updated', true);
    $correct(2, 4)->assertJsonPath('updated', false);
    ($this->send)($review)->assertJsonPath('alreadySent', 1)->assertJsonPath('draft', $later)->assertJsonPath('total', '375.00');
    ($this->order)('view')->assertJsonPath('total', '375.00')->assertJsonPath('rounds.0.lines.0.amount', '240.00')
        ->assertJsonPath('rounds.0.lines.0.published_price_at_send', '135.00')->assertJsonPath('rounds.0.lines.0.note', 'No onion')
        ->assertJsonPath('rounds.0.lines.1.note', null)->assertJsonPath('rounds.0.lines.1.amount', '135.00');
    $this->assertDatabaseCount('order_rounds', 1)->assertDatabaseCount('preparation_requests', 2)->assertDatabaseHas('bills', ['id' => $this->bill, 'guest_count' => 7]);
    $changes = DB::table('guest_count_changes')->where('bill_id', $this->bill)->orderBy('id')->get();
    expect($changes->pluck('previous_count')->all())->toBe([2, 4])
        ->and($changes->pluck('new_count')->all())->toBe([4, 7])
        ->and($changes->pluck('changed_by')->unique()->all())->toBe([$this->team->memberships()->sole()->id])
        ->and($changes->pluck('changed_at')->filter())->toHaveCount(2);
});

it('preserves line identity and capture time when changing quantity after publication', function () {
    $line = ($this->add)($this->burger, 2, 'No onion')->json('draft.0');
    $this->burger->update(['price' => '135']);
    $this->burger->publish($this->burger->draftRevision());
    $review = ($this->order)('edit', ['line' => $line['id'], 'version' => 1, 'quantity' => 3, 'note' => 'No onion'])->json('review');
    ($this->send)($review)->assertJsonPath('sent', 1);
    ($this->order)('view')->assertJsonPath('total', '360.00')->assertJsonCount(1, 'rounds.0.lines')
        ->assertJsonPath('rounds.0.lines.0.captured_at', $line['captured_at'])->assertJsonPath('rounds.0.lines.0.id', $line['id'])->assertJsonPath('rounds.0.lines.0.note', 'No onion');
});

it('checks each dish separately and invalidates a round after any addition, edit or removal', function () {
    $first = ($this->add)($this->burger, 2);
    $second = ($this->add)($this->burger, 2);
    ($this->send)($first->json('review'))->assertJsonPath('issue', 'changed');
    $edit = ['line' => $first->json('draft.0.id'), 'version' => 1, 'quantity' => 3, 'note' => null];
    ($this->order)('edit', $edit)->assertJsonPath('draft.0.quantity', 3);
    ($this->send)($second->json('review'))->assertJsonPath('issue', 'changed');
    $other = ['line' => $second->json('draft.1.id'), 'note' => 'No salt'] + $edit;
    ($this->order)('edit', $other)->assertJsonPath('draft.1.note', 'No salt')->assertJsonPath('draft.0.quantity', 3);
    ($this->order)('edit', ['quantity' => 4] + $edit)->assertJsonPath('issue', 'conflict')->assertJsonPath('draft.0.quantity', 3);
    $before = ($this->order)('edit', ['version' => 2, 'quantity' => 5] + $edit)->json('review');
    ($this->order)('edit', ['version' => 2, 'quantity' => 4] + $edit)->assertJsonPath('issue', 'conflict')->assertJsonPath('draft.0.quantity', 5);
    ($this->order)('remove', $edit)->assertJsonPath('issue', 'conflict');
    ($this->order)('remove', ['version' => 3] + $edit)->assertJsonCount(1, 'draft');
    ($this->order)('edit', $edit)->assertJsonPath('issue', 'gone')->assertJsonCount(1, 'draft');
    ($this->send)($before)->assertJsonPath('issue', 'changed')->assertJsonPath('total', '0');
    $this->assertDatabaseEmpty('order_rounds')->assertDatabaseEmpty('preparation_requests');
});

it('routes legacy and unassigned products to General and applies only published direct handoff', function () {
    $water = ($this->publish)('Water', '10');
    $area = $this->branch->workAreas()->make();
    $area->forceFill(['effective' => ['name' => 'Bar', 'active' => true], 'applied_at' => now()])->save();
    $this->branch->areaAssignments()->make()->forceFill(['restaurant_id' => $this->team->id, 'product_id' => $water->id, 'area_id' => $area->id, 'applied_at' => now()])->save();
    $legacy = $this->burger->published;
    unset($legacy['requires_preparation']);
    $this->burger->forceFill(['published' => $legacy])->save();
    expect($this->burger->publicationStatus())->toBe('Published');
    $revision = $water->draftRevision();
    $water->update(['requires_preparation' => false]);
    expect($water->publicationStatus())->toBe('Unpublished changes')->and($water->publish($revision))->toHaveKey('publication');
    ($this->add)($this->burger);
    ($this->add)($this->burger);
    ($this->send)(($this->add)($water)->json('review'))->assertJsonPath('rounds.0.lines.2.destination', 'Bar');
    expect(DB::table('preparation_requests')->orderBy('line_id')->pluck('area_id')->all())->toBe([null, null, $area->id]);
    $area->forceFill(['effective' => ['name' => 'Bar', 'active' => false]])->save();
    ($this->send)(($this->add)($water)->json('review'))->assertJsonPath('rounds.0.lines.0.inactive_area', 'Bar')
        ->assertJsonPath('rounds.0.lines.0.destination', 'General preparation')->assertJsonPath('rounds.1.lines.2.destination', 'Bar');
    $water->publish($water->draftRevision());
    ($this->add)($this->burger);
    ($this->send)(($this->add)($water)->json('review'))->assertJsonPath('rounds.0.lines.0.status', 'Pending')
        ->assertJsonPath('rounds.0.lines.1.status', 'Ready')->assertJsonPath('rounds.0.lines.1.destination', null);
    ($this->send)(($this->add)($water)->json('review'))->assertJsonPath('rounds.0.number', 4)->assertJsonPath('total', '400.00')
        ->assertJsonPath('rounds.3.lines.2.status', 'Pending')->assertJsonPath('rounds.3.lines.2.destination', 'Bar');
    $this->assertDatabaseCount('preparation_requests', 5)->assertDatabaseCount('product_area_assignments', 1)->assertDatabaseHas('product_area_assignments', ['area_id' => $area->id]);
});

it('rejects the entire round if a dish is no longer published', function () {
    $water = ($this->publish)('Water', '0');
    ($this->add)($water);
    $review = ($this->add)($this->burger)->json('review');
    $this->burger->forceFill(['published' => null])->save();
    ($this->send)($review)->assertJsonPath('issue', 'unavailable')->assertJsonCount(2, 'draft')->assertJsonPath('total', '0');
    ($this->add)($this->burger)->assertJsonPath('issue', 'unavailable');
    $this->assertDatabaseEmpty('preparation_requests')->assertDatabaseEmpty('order_rounds');
});

it('numbers rounds per visit and orders per branch without accepting another branch’s visit or assignment', function () {
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $south->forceFill(['table_service' => true])->save();
    $table = $south->tables()->create(['name' => '5']);
    $table->forceFill(['is_active' => true, 'applied_at' => now()])->save();
    $area = $south->workAreas()->make();
    $area->forceFill(['effective' => ['name' => 'Grill', 'active' => true], 'applied_at' => now()])->save();
    $south->areaAssignments()->make()->forceFill(['restaurant_id' => $this->team->id, 'product_id' => $this->burger->id, 'area_id' => $area->id, 'applied_at' => now()])->save();
    $url = "https://localhost/service/{$this->team->slug}/branches/{$south->id}";
    $bill = $this->postJson($url.'/bills', ['table' => $table->id, 'guests' => 2])->assertOk()->json('tables.0.orderBill');
    ($this->order)('view', compact('bill'))->assertForbidden();
    $add = ['action' => 'add', 'product' => $this->burger->id, 'quantity' => 1, 'bill' => $bill, 'operation' => (string) Str::uuid()];
    ($this->order)('add', $add)->assertForbidden();
    $review = $this->postJson($url.'/orders', $add)->assertOk()->json('review');
    ($this->order)('send', compact('bill', 'review'))->assertForbidden();
    $this->postJson($url.'/orders', ['action' => 'send', 'bill' => $bill, 'review' => $review])
        ->assertJsonPath('rounds.0.order', 1)->assertJsonPath('rounds.0.lines.0.destination', 'Grill');
    ($this->send)(($this->add)($this->burger)->json('review'))->assertJsonPath('rounds.0.order', 1)
        ->assertJsonPath('rounds.0.lines.0.destination', 'General preparation');
    $next = $this->branch->tables()->create(['name' => '8']);
    $next->forceFill(['is_active' => true, 'applied_at' => now()])->save();
    $this->bill = ($this->seat)($next);
    ($this->send)(($this->add)($this->burger)->json('review'))->assertJsonPath('rounds.0.order', 2)->assertJsonPath('rounds.0.number', 1);
});

it('keeps visits separate and rejects the owner after reassignment or visit end', function () {
    $first = ($this->add)($this->burger);
    $table = $this->branch->tables()->create(['name' => '8']);
    $table->forceFill(['is_active' => true, 'applied_at' => now()])->save();
    $other = ($this->seat)($table);
    ($this->order)('view', ['bill' => $other])->assertJsonCount(0, 'draft');
    $waiter = $this->team->memberships()->create(['user_id' => User::factory()->create()->id]);
    $visit = DB::table('bills')->where('id', $this->bill);
    $original = $visit->value('waiter_id');
    $visit->update(['waiter_id' => $waiter->id]);
    ($this->order)('remove', ['line' => $first->json('draft.0.id'), 'version' => 1])->assertForbidden();
    ($this->order)('send', ['review' => $first->json('review')])->assertForbidden();
    $visit->update(['waiter_id' => $original, 'visit_ended_at' => now()]);
    ($this->order)('send', ['review' => $first->json('review')])->assertForbidden();
    ($this->order)('view', ['bill' => ($this->seat)($this->table)])->assertJsonCount(0, 'draft');
});
