<?php

namespace App\Data;

use App\Enums\BillCancellationReason;
use App\Enums\OrderAction;
use InvalidArgumentException;

final readonly class OrderInput
{
    public function __construct(
        public int $bill, public OrderAction $action, public ?int $product = null,
        public ?int $line = null, public ?int $version = null, public ?int $quantity = null,
        public ?string $note = null, public ?string $review = null,
        public ?string $operation = null, public ?BillCancellationReason $reason = null,
    ) {
        if ($action === OrderAction::Cancel && (! $review || ! $reason?->acceptsNote($note))) {
            throw new InvalidArgumentException('Cancellation requires a reviewed bill, a reason and a visible note for Other.');
        }
        if ($bill < 1 || (in_array($action, [OrderAction::Add, OrderAction::Edit, OrderAction::Remove], true) && ! $operation)
            || ($action === OrderAction::Add && $product < 1)
            || (in_array($action, [OrderAction::Edit, OrderAction::Remove], true) && ($line < 1 || $version < 1))
            || (in_array($action, [OrderAction::Add, OrderAction::Edit], true) && ($quantity < 1 || $quantity > 9999))
            || (in_array($action, [OrderAction::Send, OrderAction::Discard, OrderAction::RequestPayment, OrderAction::ResumeOrdering], true) && ! $review)) {
            throw new InvalidArgumentException('Incomplete order operation.');
        }
    }
}
