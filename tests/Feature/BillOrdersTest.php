<?php

use App\Actions\Teams\CreateTeam;
use App\Data\OrderInput;
use App\Data\RoleDefinition;
use App\Enums\BillCancellationReason;
use App\Enums\OrderAction;
use App\Enums\RoleTemplate;
use App\Models\User;
use App\Services\EstablishmentChanges;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use Illuminate\Support\Arr;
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
    $this->seat = function ($table) {
        $row = $this->getJson($this->url.'/bills')->assertOk()->collect('tables')->firstWhere('id', $table->id);

        return $this->postJson($this->url.'/bills', ['table' => $table->id, 'guests' => 2, 'seatingVersion' => $row['seatingVersion']])
            ->assertJsonPath('opened', true)->collect('tables')->firstWhere('id', $table->id)['orderBill'];
    };
    $this->bill = ($this->seat)($this->table);
    $this->order = fn ($action, $data = []) => $this->postJson($this->url.'/orders', $data + ['bill' => $this->bill, 'action' => $action, 'operation' => (string) Str::uuid()]);
    $this->add = fn ($product, $quantity = 1, $note = null) => ($this->order)('add', ['product' => $product->id, 'quantity' => $quantity, 'note' => $note])->assertOk();
    $this->send = fn ($review) => ($this->order)('send', compact('review'))->assertOk();
});

it('requires a reviewed bill, a reason and an explanation for Other while the owner is still active', function () {
    $review = ($this->order)('view')->assertOk()->json('cancellationReview');
    ($this->order)('cancel', ['reason' => 'duplicate-seating'])->assertJsonValidationErrors('review');
    ($this->order)('cancel', compact('review'))->assertJsonValidationErrors('reason');
    ($this->order)('cancel', ['review' => $review, 'reason' => 'paid'])->assertJsonValidationErrors('reason');
    $other = ['review' => $review, 'reason' => 'other'];
    ($this->order)('cancel', $other)->assertJsonValidationErrors('note');
    ($this->order)('cancel', $other + ['note' => " \t\n\u{00a0}"])->assertJsonValidationErrors('note');
    $this->team->memberships()->update(['status' => 'inactive']);
    ($this->order)('cancel', $other + ['note' => 'Moved to the patio'])->assertForbidden();
    $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $this->bill, 'visit_ended_at' => null]);
});

it('keeps the visit and draft open until Other has a visible explanation that can be stored intact', function () {
    $draft = ($this->add)($this->burger);
    $cancel = ['reason' => 'other', 'review' => $draft->json('cancellationReview')];
    ($this->order)('cancel', ['reason' => 'duplicate-seating', 'note' => "Moved\0 to the patio"] + $cancel)->assertJsonValidationErrors('note');
    foreach (["\u{2066}", "\u{fff9}", "\u{2066}\0Patio", "Moved\0 to the patio", "\0Patio", "Patio\0"] as $note) {
        ($this->order)('cancel', $cancel + compact('note'))->assertUnprocessable()->assertJsonValidationErrors('note');
        expect(fn () => new OrderInput($this->bill, OrderAction::Cancel, note: $note, review: $cancel['review'], reason: BillCancellationReason::Other))
            ->toThrow(InvalidArgumentException::class);
    }
    $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $this->bill, 'visit_ended_at' => null])
        ->assertDatabaseHas('order_lines', ['id' => $draft->json('draft.0.id'), 'bill_id' => $this->bill, 'round_id' => null]);

    $note = "Moved to \u{fff9}\u{2066}Patio\u{2069}";
    ($this->order)('cancel', $cancel + ['note' => "  $note\n"])->assertJsonPath('cancelled', true);
    $this->assertDatabaseHas('bill_cancellations', ['bill_id' => $this->bill, 'note' => $note]);
});

it('requires a fresh cancellation review after only the guest count changes', function () {
    $draft = ($this->add)($this->burger);
    $floor = $this->postJson($this->url.'/bills', [
        'table' => $this->table->id, 'visit' => $this->bill, 'previous' => 2, 'guests' => 7,
    ])->assertJsonPath('result', 'updated');
    expect($floor->json('tables.0.seatingVersion'))->toBeGreaterThan($draft->json('seatingVersion'));

    $cancel = fn ($ticket) => ($this->order)('cancel', ['reason' => 'duplicate-seating', 'review' => $ticket->json('cancellationReview')]);
    $current = $cancel($draft)->assertJsonPath('issue', 'bill-changed')->assertJsonPath('guests', 7)
        ->assertJsonPath('seatingVersion', $floor->json('tables.0.seatingVersion'))
        ->assertJsonPath('review', $draft->json('review'))->assertJsonPath('draft', $draft->json('draft'));
    $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $this->bill, 'visit_ended_at' => null, 'guest_count' => 7])
        ->assertDatabaseHas('order_lines', ['id' => $draft->json('draft.0.id'), 'bill_id' => $this->bill]);

    $cancel($current)->assertJsonPath('cancelled', true);
    $this->assertDatabaseCount('bill_cancellations', 1)->assertDatabaseEmpty('order_lines');
});

it('requires a fresh cancellation review when only the applied table name changes', function () {
    $draft = ($this->add)($this->burger);
    $this->table->update(['name' => 'Garden']);

    $cancel = fn ($ticket) => ($this->order)('cancel', ['reason' => 'duplicate-seating', 'review' => $ticket->json('cancellationReview')]);
    $current = $cancel($draft)->assertJsonPath('issue', 'bill-changed')->assertJsonPath('tableName', 'Garden')
        ->assertJsonPath('seatingVersion', $draft->json('seatingVersion'))->assertJsonPath('draft', $draft->json('draft'));
    $this->assertDatabaseEmpty('bill_cancellations')->assertDatabaseHas('bills', ['id' => $this->bill, 'visit_ended_at' => null]);

    $cancel($current)->assertJsonPath('cancelled', true);
    $this->assertDatabaseHas('bill_cancellations', ['bill_id' => $this->bill])->assertDatabaseEmpty('order_lines');
});

it('releases an active table once and keeps stale cancellations and guest edits off the next visit', function () {
    $first = $this->bill;
    $actor = $this->team->memberships()->sole()->id;
    $version = $this->getJson($this->url.'/bills')->json('tables.0.seatingVersion');
    $cancel = ['reason' => 'opened-by-mistake', 'review' => ($this->order)('view')->json('cancellationReview')];
    ($this->order)('cancel', $cancel)->assertJsonPath('cancelled', true)->assertJsonPath('floor.tables.0.id', $this->table->id)
        ->assertJsonMissingPath('floor.tables.0.visit')->assertJsonMissingPath('floor.tables.0.bill');
    $this->postJson($this->url.'/bills', ['table' => $this->table->id, 'guests' => 2, 'seatingVersion' => $version])
        ->assertJsonPath('opened', false)->assertJsonMissingPath('tables.0.visit');
    $edit = ['table' => $this->table->id, 'visit' => $first, 'previous' => 2, 'guests' => 5];
    $this->postJson($this->url.'/bills', $edit)->assertJsonPath('result', 'stale');
    $this->bill = ($this->seat)($this->table);
    expect($this->bill)->not->toBe($first);
    ($this->order)('cancel', ['bill' => $first] + $cancel)->assertForbidden();
    ($this->order)('cancel', $cancel)->assertJsonPath('issue', 'bill-changed');
    $this->postJson($this->url.'/bills', $edit)->assertJsonPath('result', 'stale')->assertJsonPath('tables.0.bill.id', $this->bill);
    $event = DB::table('bill_cancellations')->sole();
    expect($event->bill_id)->toBe($first)->and($event->cancelled_by)->toBe($actor)
        ->and($event->reason)->toBe('opened-by-mistake')->and($event->cancelled_at)->not->toBeNull();
    $this->assertDatabaseHas('bills', ['id' => $first, 'guest_count' => 2, 'visit_ended_at' => $event->cancelled_at, 'awaiting_payment' => false])
        ->assertDatabaseHas('bills', ['id' => $this->bill, 'guest_count' => 2, 'visit_ended_at' => null])
        ->assertDatabaseEmpty('guest_count_changes')->assertDatabaseEmpty('bill_checkout_events');
});

it('discards only the reviewed draft without taking over another waiter’s inactive table', function () {
    $actor = $this->team->memberships()->sole()->id;
    $waiter = $this->team->memberships()->create(['user_id' => User::factory()->create()->id]);
    $first = ($this->add)($this->burger, 2, 'No onion');
    $second = ($this->add)($this->burger, 1, 'Extra cheese');
    $cancel = fn ($ticket) => ($this->order)('cancel', ['reason' => 'other', 'note' => 'Moved to another table', 'review' => $ticket->json('cancellationReview')]);
    $cancel($first)->assertJsonPath('issue', 'bill-changed')->assertJsonCount(2, 'draft');
    $edited = ($this->order)('edit', ['line' => $first->json('draft.0.id'), 'version' => 1, 'quantity' => 2, 'note' => 'No garlic']);
    $cancel($second)->assertJsonPath('issue', 'bill-changed')->assertJsonPath('draft.0.note', 'No garlic');
    DB::table('bills')->where('id', $this->bill)->update(['waiter_id' => $waiter->id]);
    $current = $cancel($edited)->assertJsonPath('issue', 'bill-changed')->assertJsonPath('canOrder', false);
    $this->assertDatabaseCount('order_lines', 2)->assertDatabaseEmpty('bill_cancellations');
    $this->table->forceFill(['is_active' => false])->save();
    $before = $this->getJson($this->url.'/bills')->assertJsonCount(1, 'tables')->json('tables.0.seatingVersion');
    $hidden = [$this->table->id => $before + 1];
    $cancel($current)->assertJsonPath('cancelled', true)->assertJsonPath('floor.tables', [])->assertJsonPath('floor.hiddenTableVersions', $hidden);
    $this->getJson($this->url.'/bills')->assertJsonPath('hiddenTableVersions', $hidden)->assertJsonPath('tables', []);
    $cancel($current)->assertForbidden();
    $this->postJson($this->url.'/bills', ['table' => $this->table->id, 'guests' => 2, 'seatingVersion' => $this->table->refresh()->seating_version])->assertJsonPath('opened', false);
    $event = DB::table('bill_cancellations')->sole();
    $lines = json_decode($event->discarded_lines, true, flags: JSON_THROW_ON_ERROR);
    expect($event->cancelled_by)->toBe($actor)->and($event->reason)->toBe('other')->and($event->note)->toBe('Moved to another table')
        ->and(array_column($lines, 'quantity'))->toBe([2, 1])->and(array_column($lines, 'note'))->toBe(['No garlic', 'Extra cheese']);
    $this->assertDatabaseHas('bills', ['id' => $this->bill, 'dining_table_id' => $this->table->id, 'waiter_id' => $waiter->id, 'visit_ended_at' => $event->cancelled_at])
        ->assertDatabaseEmpty('order_lines')->assertDatabaseEmpty('order_rounds')->assertDatabaseEmpty('preparation_requests');
});

it('requires a positive submitted total and a fresh review of every unsent line', function () {
    ($this->order)('request-payment')->assertUnprocessable();
    $empty = ($this->order)('view')->assertJsonPath('checkoutReview', null);
    $free = ($this->publish)('Sample', '0');
    $zero = ($this->send)(($this->add)($free)->json('review'))->assertJsonPath('checkoutReview', null)->assertJsonMissingPath('cancellationReview');
    ($this->order)('cancel', ['review' => $empty->json('cancellationReview'), 'reason' => 'duplicate-seating'])
        ->assertJsonPath('issue', 'bill-changed')->assertJsonCount(1, 'rounds');
    $this->assertDatabaseEmpty('bill_cancellations');
    ($this->order)('request-payment', ['review' => $zero->json('review')])->assertJsonPath('issue', 'bill-changed');

    $first = ($this->send)(($this->add)($this->burger)->json('review'))->json('checkoutReview');
    $cake = ($this->publish)('Cake', '95');
    $draft = ($this->add)($cake);
    ($this->order)('request-payment', ['review' => $first])->assertJsonPath('issue', 'bill-changed');
    ($this->order)('request-payment', ['review' => $draft->json('checkoutReview')])->assertJsonPath('issue', 'bill-changed');
    $sent = ($this->send)($draft->json('review'));
    ($this->order)('request-payment', ['review' => $first])->assertJsonPath('issue', 'bill-changed')->assertJsonPath('total', '215.00');
    $draft = ($this->add)($cake, 2);
    $edit = ['line' => $draft->json('draft.0.id'), 'version' => 1, 'quantity' => 2, 'note' => 'Separate plates'];
    $updated = ($this->order)('edit', $edit);
    ($this->order)('discard', ['review' => $draft->json('checkoutReview')])->assertJsonPath('issue', 'bill-changed')->assertJsonPath('draft.0.note', 'Separate plates');
    $this->assertDatabaseEmpty('bill_checkout_events');
    $discarded = ($this->order)('discard', ['review' => $updated->json('checkoutReview')])
        ->assertJsonPath('seatingVersion', $updated->json('seatingVersion'))
        ->assertJsonCount(0, 'draft')->assertJsonPath('rounds', $sent->json('rounds'))->assertJsonPath('awaitingPayment', false);
    expect($discarded->json('checkoutReview'))->not->toBe($sent->json('checkoutReview'));
    $event = DB::table('bill_checkout_events')->sole();
    expect($event->action)->toBe('discard')->and(json_decode($event->discarded_lines, true)[0]['note'])->toBe('Separate plates');
});

it('pauses all open-only work on an inactive occupied table and rejects late confirmations across cycles', function () {
    $review = ($this->add)($this->burger, 2)->json('review');
    $sent = ($this->send)($review);
    $this->table->forceFill(['is_active' => false])->save();
    $request = ['review' => $sent->json('checkoutReview')];
    $paused = ($this->order)('request-payment', $request)->assertJsonPath('awaitingPayment', true)
        ->assertJsonPath('canOrder', false)->assertJsonPath('menu', [])->assertJsonPath('rounds', $sent->json('rounds'));
    expect($paused->json('seatingVersion'))->toBeGreaterThan($sent->json('seatingVersion'));
    $this->getJson($this->url.'/bills')->assertJsonPath('tables.0.visit.awaitingPayment', true)->assertJsonPath('tables.0.visit.inactive', true)
        ->assertJsonPath('tables.0.seatingVersion', $paused->json('seatingVersion'))
        ->assertJsonMissingPath('tables.0.visit.editableId')->assertJsonMissingPath('tables.0.orderBill');
    $this->postJson($this->url.'/bills', ['table' => $this->table->id, 'visit' => $this->bill, 'previous' => 2, 'guests' => 5])->assertJsonPath('result', 'stale');
    $this->postJson($this->url.'/bills', ['table' => $this->table->id, 'guests' => 3, 'seatingVersion' => $this->table->refresh()->seating_version])->assertJsonPath('opened', false);
    ($this->add)($this->burger)->assertJsonPath('issue', 'bill-changed');
    ($this->send)($review)->assertJsonPath('issue', 'bill-changed')->assertJsonMissingPath('alreadySent');
    foreach (['edit', 'remove'] as $action) {
        ($this->order)($action, ['line' => $sent->json('rounds.0.lines.0.id'), 'version' => 1, 'note' => null, 'quantity' => 5])->assertJsonPath('issue', 'bill-changed');
    }
    $resume = ['review' => $paused->json('checkoutReview')];
    $open = ($this->order)('resume-ordering', $resume)->assertJsonPath('canOrder', true)->assertJsonPath('rounds', $sent->json('rounds'));
    expect($open->json('seatingVersion'))->toBeGreaterThan($paused->json('seatingVersion'));
    $this->getJson($this->url.'/bills')->assertJsonPath('tables.0.seatingVersion', $open->json('seatingVersion'));
    ($this->order)('request-payment', $request)->assertJsonPath('issue', 'bill-changed')->assertJsonPath('awaitingPayment', false);
    ($this->order)('request-payment', ['review' => $open->json('checkoutReview')])->assertJsonPath('awaitingPayment', true);
    ($this->order)('resume-ordering', $resume)->assertJsonPath('issue', 'bill-changed')->assertJsonPath('awaitingPayment', true);
    $waiter = $this->team->memberships()->sole()->id;
    $this->assertDatabaseCount('bills', 1)->assertDatabaseHas('bills', ['id' => $this->bill, 'waiter_id' => $waiter, 'guest_count' => 2, 'visit_ended_at' => null])
        ->assertDatabaseEmpty('guest_count_changes')->assertDatabaseCount('order_lines', 1)->assertDatabaseCount('preparation_requests', 1);
    $events = DB::table('bill_checkout_events')->orderBy('version')->get();
    expect($events->pluck('action')->all())->toBe(['request-payment', 'resume-ordering', 'request-payment'])
        ->and($events->pluck('changed_by')->unique()->all())->toBe([$waiter])->and($events->pluck('changed_at')->filter())->toHaveCount(3)
        ->and($events->pluck('total')->unique()->all())->toBe(['240.00']);
});

it('binds a resume review to the current visit and active assigned employee', function () {
    $pause = function () {
        $sent = ($this->send)(($this->add)($this->burger)->json('review'));

        return ($this->order)('request-payment', ['review' => $sent->json('checkoutReview')])->assertJsonPath('awaitingPayment', true)->json('checkoutReview');
    };
    $old = $pause();
    $ended = $this->bill;
    DB::table('bills')->where('id', $ended)->update(['visit_ended_at' => now()]);
    $this->bill = ($this->seat)($this->table);
    $current = $pause();
    ($this->order)('resume-ordering', ['bill' => $ended, 'review' => $old])->assertForbidden();
    ($this->order)('resume-ordering', ['review' => $old])->assertJsonPath('issue', 'bill-changed')->assertJsonPath('awaitingPayment', true);
    $this->team->memberships()->update(['status' => 'inactive']);
    ($this->order)('resume-ordering', ['review' => $current])->assertForbidden();
    $this->assertDatabaseCount('bill_checkout_events', 2)->assertDatabaseHas('bills', ['id' => $this->bill, 'awaiting_payment' => true]);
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
    $correct(2, 4)->assertJsonPath('result', 'updated');
    $correct(2, 4)->assertJsonPath('result', 'stale');
    $after = ($this->order)('view')->assertJsonPath('guests', 4)->json();
    $seating = ['guests', 'seatingVersion', 'cancellationReview'];
    expect(Arr::except($after, $seating))->toBe(Arr::except($before, $seating));
    $this->burger->publish($this->burger->draftRevision());
    $review = ($this->add)($this->burger)->assertJsonPath('draft.1.unit_price', '135.00')->json('review');
    ($this->send)($review)->assertJsonPath('total', '375.00')->assertJsonCount(0, 'draft');
    $this->burger->update(['price' => '145']);
    $this->burger->publish($this->burger->draftRevision());
    $later = ($this->add)($this->burger)->assertJsonPath('draft.0.unit_price', '145.00')->json('draft');
    $correct(4, 7)->assertJsonPath('result', 'updated');
    $correct(2, 4)->assertJsonPath('result', 'stale');
    ($this->send)($review)->assertJsonPath('alreadySent', 1)->assertJsonPath('guests', 7)->assertJsonPath('draft', $later)->assertJsonPath('total', '375.00');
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

it('returns only explicitly granted submitted destinations even for the owner and matching station names', function () {
    $north = $this->branch;
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    foreach ([$north, $south] as $branch) {
        $area = $branch->workAreas()->make();
        $area->forceFill(['effective' => ['name' => 'Kitchen', 'active' => true], 'applied_at' => now()])->save();
        $branch->areaAssignments()->make()->forceFill(['restaurant_id' => $this->team->id, 'product_id' => $this->burger->id, 'area_id' => $area->id, 'applied_at' => now()])->save();
    }
    $stations = array_flip($north->ticketStations());
    $key = $stations['Kitchen'];
    $url = $this->url.'/tickets?stations[]='.$key;
    $this->getJson($url)->assertForbidden();
    $roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($this->team->id, 'Kitchen', RoleTemplate::CustomService, [
        'tickets:view' => ['scope' => 'named_branches', 'branches' => [$north->id], 'stations' => [$key => 'Kitchen']],
    ]);
    $role = $roles->create($this->team, $this->team->owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($this->team, $this->team->owner, $this->team->owner, $role);
    $this->getJson($url.'&stations[]='.$north->id.':general')->assertForbidden();
    $this->getJson($this->url.'/tickets?stations[]='.$south->id.':'.$area->id)->assertForbidden();
    $this->getJson($url, ['X-Service-Session' => 'old'])->assertConflict();
    $south->forceFill(['table_service' => true])->save();
    $other = $south->tables()->create(['name' => '5']);
    $other->forceFill(['applied_at' => now(), 'is_active' => true])->save();
    $northUrl = $this->url;
    $northBill = $this->bill;
    $this->url = "https://localhost/service/{$this->team->slug}/branches/{$south->id}";
    $this->bill = ($this->seat)($other);
    ($this->send)(($this->add)($this->burger, 3, 'South only')->json('review'));
    $this->getJson($this->url.'/tickets?stations[]='.$south->id.':'.$area->id)->assertForbidden();
    $this->url = $northUrl;
    $this->bill = $northBill;
    ($this->add)($this->burger, 2, 'No onions');
    $this->getJson($url)->assertExactJson([]);
    ($this->send)(($this->add)(($this->publish)('Secret dish'))->json('review'));
    $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.lines', [
        ['name' => 'Burger', 'quantity' => 2, 'note' => 'No onions', 'status' => 'Pending'],
    ])->assertJsonMissingPath('0.bill')->assertJsonMissingPath('0.total');
    $kitchen = $north->workAreas()->sole();
    $kitchen->forceFill(['effective' => ['name' => 'Grill', 'active' => true]])->save();
    $sent = ($this->send)(($this->add)($this->burger)->json('review'));
    $snapshot = fn () => $this->getJson($url)->assertOk()->collect()->map(fn ($ticket) => Arr::except($ticket, 'elapsedMs'))->all();
    $tickets = $snapshot();
    expect(array_column($tickets, 'station'))->toBe(["Kitchen #$kitchen->id", 'Grill']);
    $paused = ($this->order)('request-payment', ['review' => $sent->json('checkoutReview')])->assertJsonPath('awaitingPayment', true);
    expect($snapshot())->toBe($tickets);
    ($this->order)('resume-ordering', ['review' => $paused->json('checkoutReview')])->assertJsonPath('awaitingPayment', false);
    expect($snapshot())->toBe($tickets);
    $this->postJson($url, ['status' => 'Ready'])->assertStatus(405);
    $this->getJson($url)->assertJsonPath('0.lines.0.status', 'Pending');
    $roles->remove($this->team, $this->team->owner, $this->team->owner, $role);
    $this->getJson($url)->assertForbidden();
});

it('keeps bill reads, ordering, production and delivery unavailable to a ticket reader', function () {
    ($this->send)(($this->add)($this->burger)->json('review'));
    $reader = User::factory()->create();
    $this->team->memberships()->create(['user_id' => $reader->id]);
    $entry = ['scope' => 'named_branches', 'branches' => [$this->branch->id]];
    $definition = new RoleDefinition($this->team->id, 'General reader', RoleTemplate::CustomService, [
        'service:access' => $entry, 'tickets:view' => $entry + ['stations' => $this->branch->ticketStations()],
    ]);
    $roles = app(RoleAdministration::class);
    $role = $roles->create($this->team, $this->team->owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($this->team, $this->team->owner, $reader, $role);
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($reader->email, 'password');
    $this->withCookie('__Host-mechero_personal_service', $credential);
    $session = $this->get($this->url)->assertOk()->inertiaProps('session');
    $this->withHeader('X-Service-Session', $session);
    $url = $this->url.'/tickets?stations[]='.$this->branch->id.':general';
    $this->getJson($url)->assertJsonPath('0.lines.0.name', 'Burger');
    $this->getJson($this->url.'/bills')->assertJsonMissingPath('tables');
    ($this->order)('view')->assertForbidden();
    ($this->order)('add', ['quantity' => 1, 'product' => $this->burger->id])->assertForbidden();
    foreach (['start', 'ready', 'deliver'] as $action) {
        $this->postJson($url, compact('action'))->assertStatus(405);
        ($this->order)($action)->assertUnprocessable();
    }
    $this->getJson($url)->assertJsonPath('0.lines.0.status', 'Pending');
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

it('keeps the same-numbered table and its unsent items intact when another branch cancels a bill', function () {
    $south = $this->team->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $south->forceFill(['table_service' => true])->save();
    $table = $south->tables()->create(['name' => $this->table->name]);
    $table->forceFill(['is_active' => true, 'applied_at' => now()])->save();
    $url = "https://localhost/service/{$this->team->slug}/branches/{$south->id}";
    $floor = $this->postJson($url.'/bills', ['table' => $table->id, 'guests' => 9, 'seatingVersion' => 0])->assertJsonPath('opened', true);
    $bill = $floor->json('tables.0.orderBill');
    $draft = $this->postJson($url.'/orders', [
        'bill' => $bill, 'action' => 'add', 'operation' => (string) Str::uuid(),
        'product' => $this->burger->id, 'quantity' => 2, 'note' => 'No onions',
    ])->assertOk()->assertJsonPath('draft.0.quantity', 2)->json('draft');

    $review = ($this->add)($this->burger)->json('cancellationReview');
    ($this->order)('cancel', ['review' => $review, 'reason' => 'duplicate-seating'])->assertJsonPath('cancelled', true);

    $this->getJson($url.'/bills')->assertOk()->assertJsonPath('tables.0.orderBill', $bill)
        ->assertJsonPath('tables.0.visit.guests', 9)->assertJsonPath('tables.0.seatingVersion', $floor->json('tables.0.seatingVersion'));
    $this->postJson($url.'/orders', ['bill' => $bill, 'action' => 'view'])->assertOk()->assertJsonPath('draft', $draft);
    $this->assertDatabaseCount('bill_cancellations', 1)->assertDatabaseHas('bill_cancellations', ['bill_id' => $this->bill]);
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
    $bill = $this->postJson($url.'/bills', ['table' => $table->id, 'guests' => 2, 'seatingVersion' => 0])->assertOk()->json('tables.0.orderBill');
    ($this->order)('view', compact('bill'))->assertForbidden();
    $other = $this->postJson($url.'/orders', ['bill' => $bill, 'action' => 'view'])->json('cancellationReview');
    ($this->order)('cancel', ['bill' => $bill, 'reason' => 'duplicate-seating', 'review' => $other])->assertForbidden();
    $add = ['action' => 'add', 'product' => $this->burger->id, 'quantity' => 1, 'bill' => $bill, 'operation' => (string) Str::uuid()];
    ($this->order)('add', $add)->assertForbidden();
    $review = $this->postJson($url.'/orders', $add)->assertOk()->json('review');
    ($this->order)('send', compact('bill', 'review'))->assertForbidden();
    $sent = $this->postJson($url.'/orders', ['action' => 'send', 'bill' => $bill, 'review' => $review])
        ->assertJsonPath('rounds.0.order', 1)->assertJsonPath('rounds.0.lines.0.destination', 'Grill');
    foreach (['request-payment', 'resume-ordering'] as $action) {
        $review = $sent->json('checkoutReview');
        ($this->order)($action, compact('bill', 'review'))->assertForbidden();
        $sent = $this->postJson($url.'/orders', compact('action', 'bill', 'review'))->assertOk()->assertJsonMissingPath('issue');
    }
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
    ($this->order)('view')->assertJsonMissingPath('checkoutReview');
    foreach (['request-payment', 'resume-ordering', 'discard'] as $action) {
        ($this->order)($action, ['review' => $first->json('review')])->assertForbidden();
    }
    ($this->order)('remove', ['line' => $first->json('draft.0.id'), 'version' => 1])->assertForbidden();
    ($this->order)('send', ['review' => $first->json('review')])->assertForbidden();
    $visit->update(['waiter_id' => $original, 'visit_ended_at' => now()]);
    ($this->order)('send', ['review' => $first->json('review')])->assertForbidden();
    ($this->order)('view', ['bill' => ($this->seat)($this->table)])->assertJsonCount(0, 'draft');
});
