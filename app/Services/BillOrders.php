<?php

namespace App\Services;

use App\Data\OrderInput;
use App\Enums\AccessPermission;
use App\Enums\OrderAction;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class BillOrders
{
    public function __construct(private EffectivePermissions $permissions, private DatabaseClock $clock) {}

    /**
     * Both Service sessions already hold shared restaurant and branch locks. Serialize line
     * changes on the visit, then protect publication in product ID order before numbering.
     *
     * @return array<string, mixed>
     */
    public function handle(Team $restaurant, User $actor, Branch $branch, OrderInput $input): array
    {
        return DB::transaction(function () use ($restaurant, $actor, $branch, $input) {
            $bill = DB::table('bills')->where('id', $input->bill)->whereNull('visit_ended_at')
                ->whereIn('dining_table_id', $branch->tables()->select('id'))->lockForUpdate()->first();
            if (! $bill || ! $branch->table_service || ! $this->permissions->hasAvailableServiceAccess($restaurant, $actor, $branch)
                || ! $this->permissions->has($restaurant, $actor, AccessPermission::ViewFloor, $branch)) {
                throw new AuthorizationException;
            }
            $details = $this->permissions->has($restaurant, $actor, AccessPermission::ViewBillDetails, $branch);
            $member = $restaurant->memberships()->where('user_id', $actor->id)->sole();
            $assigned = $member->id === $bill->waiter_id;
            $take = $assigned && $this->permissions->has($restaurant, $actor, AccessPermission::TakeOrders, $branch);
            $request = $assigned && $details && $this->permissions->has($restaurant, $actor, AccessPermission::RequestPayment, $branch);
            $resume = $assigned && $details && $this->permissions->has($restaurant, $actor, AccessPermission::ResumeOrdering, $branch);
            $cancel = $details && $this->permissions->has($restaurant, $actor,
                $assigned ? AccessPermission::CancelOwnEmptyBills : AccessPermission::CancelAnyEmptyBill, $branch);
            $allowed = match ($input->action) {
                OrderAction::View => $details || ($take && ! $bill->awaiting_payment),
                OrderAction::RequestPayment => $request,
                OrderAction::ResumeOrdering => $resume,
                OrderAction::Discard => $request && $take,
                OrderAction::Cancel => $cancel,
                default => $take,
            };
            if (! $allowed) {
                throw new AuthorizationException;
            }

            $draft = DB::table('order_lines')->where('bill_id', $input->bill)->whereNull('round_id')->orderBy('id')->get();
            if (! $bill->awaiting_payment && ($input->action === OrderAction::Send || $input->action === OrderAction::Add)) {
                $ids = $input->action === OrderAction::Send ? $draft->pluck('product_id') : [$input->product];
                $restaurant->products()->whereIn('id', $ids)->orderBy('id')->sharedLock()->get(['id']);
            }
            $offers = $take && (! $bill->awaiting_payment || $input->action === OrderAction::ResumeOrdering) ? $restaurant->publishedOffers() : collect();
            $result = match (true) {
                $input->action === OrderAction::View, $input->action === OrderAction::Cancel => [],
                in_array($input->action, [OrderAction::RequestPayment, OrderAction::ResumeOrdering, OrderAction::Discard], true) => $this->checkout($restaurant, $bill, $input, $this->snapshot($input->bill, true, $offers)),
                (bool) $bill->awaiting_payment => ['issue' => 'bill-changed'],
                $input->action === OrderAction::Send => $this->send($branch, $bill, $input, $draft, $offers),
                default => $this->applyOnce($restaurant, $bill->waiter_id, $input, $draft->firstWhere('id', $input->line), $offers->get($input->product)),
            };
            $ticket = $this->snapshot($input->bill, $details, $offers);
            // The restaurant lock protects the applied name. Read the version after any payment change.
            $table = DB::table('dining_tables')->where('id', $bill->dining_table_id)->sole(['name', 'seating_version']);
            if ($cancel && ! $bill->awaiting_payment && $ticket['rounds']->isEmpty()) {
                $ticket['cancellationReview'] = hash('sha256', json_encode([
                    $bill->id, $bill->dining_table_id, $table->name, $bill->waiter_id, $bill->guest_count, $ticket['review'],
                ], JSON_THROW_ON_ERROR));
            }
            if ($input->action === OrderAction::Cancel) {
                if ($input->review === ($ticket['cancellationReview'] ?? null)) {
                    $this->cancel($member->id, $bill->dining_table_id, $input, $draft);

                    return ['cancelled' => true];
                }
                $result = ['issue' => 'bill-changed'];
            }
            $canOrder = $take && ! $bill->awaiting_payment;
            if ($bill->awaiting_payment ? $resume : $request) {
                $ticket['checkoutReview'] = $this->checkoutReview($bill, $ticket);
            }

            return $result + $ticket + [
                'tableName' => $table->name, 'seatingVersion' => $table->seating_version,
                'guests' => $bill->guest_count,
                'awaitingPayment' => (bool) $bill->awaiting_payment,
                'canOrder' => $canOrder, 'currency' => $restaurant->currency,
                'menu' => $canOrder ? $offers->map(fn ($offer, $id) => ['id' => $id] + $offer)->sortBy('name')->values() : [],
            ];
        }, 5);
    }

    /** @param Collection<int, stdClass> $draft */
    private function cancel(int $actor, int $table, OrderInput $input, Collection $draft): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        DB::table('bill_cancellations')->insert([
            'bill_id' => $input->bill, 'cancelled_by' => $actor, 'cancelled_at' => $now,
            'reason' => $input->reason->value, 'note' => $input->note,
            'discarded_lines' => $draft->toJson(JSON_THROW_ON_ERROR),
        ]);
        $this->discard($input->bill, $draft);
        DB::table('bills')->where('id', $input->bill)->update(['visit_ended_at' => $now]);
        DB::table('dining_tables')->where('id', $table)->increment('seating_version');
    }

    /** @param Collection<int, stdClass> $draft */
    private function discard(int $bill, Collection $draft): void
    {
        DB::table('order_lines')->where('bill_id', $bill)->whereNull('round_id')->whereIn('id', $draft->pluck('id'))->delete();
    }

    /** @param array<string, mixed> $ticket */
    private function checkoutReview(stdClass $bill, array $ticket): ?string
    {
        if ($ticket['rounds']->isEmpty() || ! BigDecimal::of($ticket['total'])->isPositive()) {
            return null;
        }

        // A request/resume cycle can return to the same total and draft.
        return hash('sha256', json_encode([$bill->id, $bill->waiter_id, $bill->checkout_version,
            (bool) $bill->awaiting_payment, $ticket['total'], $ticket['rounds']->pluck('number'), $ticket['review']], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $ticket
     * @return array<string, string>
     */
    private function checkout(Team $restaurant, stdClass $bill, OrderInput $input, array $ticket): array
    {
        $discard = $input->action === OrderAction::Discard;
        if ((bool) $bill->awaiting_payment !== ($input->action === OrderAction::ResumeOrdering)
            || $discard !== $ticket['draft']->isNotEmpty() || $input->review !== $this->checkoutReview($bill, $ticket)) {
            return ['issue' => 'bill-changed'];
        }

        if ($discard) {
            $this->discard($bill->id, $ticket['draft']);
        } else {
            DB::table('dining_tables')->where('id', $bill->dining_table_id)->increment('seating_version');
        }
        $bill->awaiting_payment = $input->action === OrderAction::RequestPayment;
        $bill->checkout_version++;
        DB::table('bills')->where('id', $bill->id)->update([
            'awaiting_payment' => $bill->awaiting_payment, 'checkout_version' => $bill->checkout_version,
        ]);
        DB::table('bill_checkout_events')->insert([
            'bill_id' => $bill->id, 'version' => $bill->checkout_version, 'action' => $input->action->value,
            'changed_by' => $bill->waiter_id, 'changed_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            'currency' => $restaurant->currency, 'total' => $ticket['total'],
            'discarded_lines' => $discard ? $ticket['draft']->toJson(JSON_THROW_ON_ERROR) : null,
        ]);

        return [];
    }

    /**
     * The visit lock serializes the receipt with the write, even after a line is deleted.
     * Return the current bill on replay, never an old snapshot or a new write.
     *
     * @param  array{name: string, price: string}|null  $offer
     * @return array<string, mixed>
     */
    private function applyOnce(Team $restaurant, int $waiter, OrderInput $input, ?stdClass $line, ?array $offer): array
    {
        $key = ['bill_id' => $input->bill, 'operation' => $input->operation];
        // Keep existing item receipts valid across the addition of cancellation fields.
        $fingerprint = hash('sha256', json_encode([$waiter, Arr::except((array) $input, 'reason')], JSON_THROW_ON_ERROR));
        $receipt = DB::table('order_operations')->where($key)->first();
        if ($receipt) {
            abort_unless($receipt->fingerprint === $fingerprint, 409);
            if (! $line && ($input->action === OrderAction::Edit || $receipt->issue === 'conflict')) {
                return ['issue' => 'gone'];
            }
            if ($input->action === OrderAction::Edit && $line->version !== $input->version + 1) {
                return ['issue' => 'conflict'];
            }

            return $receipt->issue ? ['issue' => $receipt->issue] : [];
        }

        $result = $input->action === OrderAction::Add
            ? $this->add($restaurant, $input, $offer)
            : $this->change($input, $line);
        DB::table('order_operations')->insert($key + ['fingerprint' => $fingerprint, 'issue' => $result['issue'] ?? null]);

        return $result;
    }

    /** @param array{name: string, price: string}|null $offer
     * @return array<string, mixed>
     */
    private function add(Team $restaurant, OrderInput $input, ?array $offer): array
    {
        if (! $offer) {
            return ['issue' => 'unavailable'];
        }
        DB::table('order_lines')->insert([
            'bill_id' => $input->bill, 'product_id' => $input->product, 'name' => $offer['name'],
            'currency' => $restaurant->currency, 'unit_price' => $offer['price'],
            'captured_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            'quantity' => $input->quantity, 'note' => $input->note,
        ]);

        return [];
    }

    /** @return array<string, mixed> */
    private function change(OrderInput $input, ?stdClass $saved): array
    {
        if (! $saved) {
            return ['issue' => 'gone'];
        }
        if ($saved->version !== $input->version) {
            return ['issue' => 'conflict'];
        }
        $line = DB::table('order_lines')->where('id', $saved->id);
        if ($input->action === OrderAction::Remove) {
            $line->delete();
        } else {
            $line->update(['quantity' => $input->quantity, 'note' => $input->note, 'version' => $saved->version + 1]);
        }

        return [];
    }

    /** @param Collection<int, stdClass> $draft */
    private function review(Collection $draft): string
    {
        return hash('sha256', json_encode($draft->pluck('version', 'id'), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Collection<int, stdClass>  $draft
     * @param  Collection<int, array<string, mixed>>  $offers
     * @return array<string, mixed>
     */
    private function send(Branch $branch, stdClass $bill, OrderInput $input, Collection $draft, Collection $offers): array
    {
        $rounds = DB::table('order_rounds')->where('bill_id', $bill->id);
        if ($sent = (clone $rounds)->where('review', $input->review)->first()) {
            return ['alreadySent' => $sent->number, 'warnings' => $this->routingWarnings($sent->id)];
        }
        if ($draft->isEmpty() || $this->review($draft) !== $input->review) {
            return ['issue' => 'changed'];
        }
        if ($draft->contains(fn ($line) => ! $offers->has($line->product_id))) {
            return ['issue' => 'unavailable'];
        }

        $number = $rounds->count() + 1;
        $order = DB::scalar('INSERT INTO branch_order_numbers (branch_id, last_number) VALUES (?, 1)
            ON CONFLICT (branch_id) DO UPDATE SET last_number = branch_order_numbers.last_number + 1 RETURNING last_number', [$branch->id]);
        $round = DB::table('order_rounds')->insertGetId([
            'branch_id' => $branch->id, 'bill_id' => $bill->id, 'review' => $input->review,
            'sent_by' => $bill->waiter_id, 'sent_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            'number' => $number, 'order_number' => $order,
        ]);
        $assignments = $branch->areaAssignments()->whereIn('product_id', $draft->pluck('product_id'))->pluck('area_id', 'product_id');
        $areas = $branch->workAreas()->whereIn('id', $assignments->filter())->get()->keyBy('id');
        foreach ($draft as $line) {
            $offer = $offers->get($line->product_id);
            $prepare = ($offer['requires_preparation'] ?? true) !== false;
            DB::table('order_lines')->where('id', $line->id)->update([
                'round_id' => $round, 'published_price_at_send' => $offer['price'], 'status' => $prepare ? 'Pending' : 'Ready',
            ]);
            if ($prepare) {
                $area = $areas->get($assignments->get($line->product_id));
                $active = $area?->effective['active'] ?? false;
                DB::table('preparation_requests')->insert([
                    'line_id' => $line->id, 'branch_id' => $branch->id, 'area_id' => $active ? $area->id : null,
                    'destination' => $active ? $area->effective['name'] : 'General preparation',
                    'inactive_area' => $active ? null : ($area?->effective['name'] ?? null),
                ]);
            }
        }

        return ['sent' => $number, 'warnings' => $this->routingWarnings($round)];
    }

    /** @return list<string> */
    private function routingWarnings(int $round): array
    {
        $rerouted = DB::table('order_lines')->join('preparation_requests', 'line_id', '=', 'order_lines.id')
            ->where('round_id', $round)->whereNotNull('inactive_area')->orderBy('line_id')
            ->get(['inactive_area', 'name', 'destination']);
        $warnings = [];
        foreach ($rerouted as $line) {
            $warnings[] = $line->inactive_area.' is inactive. Sent '.$line->name.' to '.$line->destination.'.';
        }

        return $warnings;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $offers
     * @return array<string, mixed>
     */
    private function snapshot(int $bill, bool $details, Collection $offers): array
    {
        $lines = DB::table('order_lines')->where('bill_id', $bill)
            ->when(! $details, fn ($query) => $query->whereNull('round_id'))
            ->leftJoin('preparation_requests', 'line_id', '=', 'order_lines.id')->orderBy('order_lines.id')
            ->get(['order_lines.*', 'destination', 'inactive_area']);
        $total = BigDecimal::zero();
        foreach ($lines as $line) {
            $amount = BigDecimal::of($line->unit_price)->multipliedBy($line->quantity);
            $line->amount = (string) $amount;
            if ($line->round_id !== null) {
                $total = $total->plus($amount);
            } else {
                $line->available = $offers->has($line->product_id);
            }
        }
        $draft = $lines->whereNull('round_id')->values();
        $result = ['draft' => $draft, 'review' => $this->review($draft)];
        if ($details) {
            $result['total'] = (string) $total;
            $result['rounds'] = DB::table('order_rounds')->where('bill_id', $bill)->orderByDesc('number')
                ->get(['id', 'number', 'order_number', 'sent_at'])->map(fn ($round) => [
                    'number' => $round->number, 'order' => $round->order_number, 'sentAt' => $round->sent_at,
                    'lines' => $lines->where('round_id', $round->id)->values(),
                ]);
        }

        return $result;
    }
}
