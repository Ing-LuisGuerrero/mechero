export type Product = {
    id: number;
    name: string;
    price: string;
    category: string;
    description?: string;
};
export type Dish = { quantity: number; note: string | null };
export type Line = Dish & {
    id: number;
    product_id: number;
    version: number;
    name: string;
    unit_price: string;
    amount: string;
    available: boolean;
    status: string | null;
    destination: string | null;
    inactive_area: string | null;
};
export type Change = { line: number; version: number } & (
    | { action: 'remove' }
    | ({ action: 'edit' } & Dish)
);
export const cancellationReasons = [
    ['opened-by-mistake', 'Opened by mistake'],
    ['guests-left-before-ordering', 'Guests left before ordering'],
    ['duplicate-seating', 'Duplicate seating'],
    ['other', 'Other'],
] as const;
export type CancellationReason = (typeof cancellationReasons)[number][0];
export type Cancellation = {
    action: 'cancel';
    review: string;
    reason: CancellationReason;
    note: string | null;
};
type Item = Change | ({ action: 'add'; product: number } & Dish);
type ItemCommand = Item & { operation: string };
type Read = { action: 'view' } | { action: 'review-bill' };
type RoundCommand = { action: 'send' | 'discard'; review: string };
type VisitCommand =
    | Cancellation
    | { action: 'request-payment' | 'resume-ordering'; review: string };
type OrderCommand = ItemCommand | RoundCommand;
export type Operation = Item | RoundCommand | VisitCommand | Read;
export type Command = OrderCommand | VisitCommand | Read;
export type Visit = {
    canOrder: boolean;
    seatingVersion: number;
    guests: number;
    awaitingPayment: boolean;
};
export type Orders = Visit & {
    tableName: string;
    checkoutReview?: string | null;
    cancellationReview?: string;
    currency: string | null;
    menu: Product[];
    draft: Line[];
    review: string;
    total?: string;
    rounds?: { number: number; order: number; lines: Line[] }[];
};
type Receipt = {
    issue?: 'unavailable' | 'changed' | 'gone' | 'conflict' | 'bill-changed';
    alreadySent?: number;
    sent?: number;
    warnings?: string[];
};
export type OrderResult = (Orders & Receipt) | { cancelled: true };
export type OrderRequest = (
    operation: (OrderCommand | VisitCommand | { action: 'view' }) & {
        bill: number;
    },
    signal: AbortSignal,
    automaticRetry: boolean,
) => Promise<OrderResult>;

export function matchesVisit(ticket: Visit, visit: Visit) {
    // A single guest correction leaves the draft and checkout state alone.
    // A gap can hide a complete request/resume cycle, even at the same total.
    return (
        ticket.awaitingPayment === visit.awaitingPayment &&
        (ticket.seatingVersion === visit.seatingVersion ||
            (ticket.seatingVersion + 1 === visit.seatingVersion &&
                ticket.guests !== visit.guests))
    );
}

type Proposal =
    | { kind: 'add'; product: Product; dish: Dish }
    | {
          kind: 'edit' | 'review';
          line: Line;
          dish: Dish;
          savedNote?: string | null;
      }
    | { kind: 'remove'; line: Line };

type Transmission<T> = {
    status: 'sending' | 'reconnecting' | 'failed';
    command: T;
};
type Snapshot = {
    orders: Orders;
    canViewDetails: boolean;
    // Consecutive floor updates can advance without changing the signed ticket.
    verifiedThrough: Visit;
};
type BillState = {
    snapshot?: Snapshot;
    receipt: Receipt & { changedLine?: number };
    panel: 'menu' | 'ticket';
    // The signed review the waiter chose to resolve, including through retries.
    review?: string;
    invalidCancellation?: Cancellation;
    // One request runs at a time. A read or a payment transition can run
    // while an earlier order still needs its own receipt.
    read?: Transmission<Read>;
    transition?: Transmission<VisitCommand>;
    order?: Transmission<OrderCommand> & { draft?: Line[] };
    proposal?: Proposal;
    filters: { category: string; search: string };
};

export const initialBill: BillState = {
    receipt: {},
    panel: 'menu',
    filters: { category: '', search: '' },
};

type Reply = {
    type: 'received';
    command: Command;
    orders: Orders;
    canViewDetails: boolean;
    receipt: Receipt;
    refresh: boolean;
};
type BillEvent =
    | { type: 'sending' | 'reconnecting' | 'failed'; command: Command }
    | Reply
    | { type: 'floor-advanced'; visit: Visit }
    | { type: 'invalid-cancellation'; command: Cancellation }
    | { type: 'show'; panel: 'menu' | 'ticket' }
    | { type: 'filter'; filters: BillState['filters'] }
    | { type: 'propose'; proposal: Proposal }
    | { type: 'change-dish'; dish: Dish }
    | {
          type:
              | 'review-change'
              | 'dismiss'
              | 'acknowledge-missing'
              | 'ordering-revoked';
      };

function isRead(command: Command): command is Read {
    return command.action === 'view' || command.action === 'review-bill';
}

function isOrder(command: Command): command is OrderCommand {
    return (
        'operation' in command ||
        command.action === 'send' ||
        command.action === 'discard'
    );
}

// Only an item receipt can advance the editor's baseline. Keep any input
// typed since autosave sent the command, including its unnormalized note.
function savedProposal(
    proposal: Proposal | undefined,
    command: ItemCommand,
    orders: Orders,
    issue: Receipt['issue'],
): Proposal | undefined {
    if (command.action === 'add') return issue ? proposal : undefined;
    const line = orders.draft.find((item) => item.id === command.line);
    if (issue === 'conflict' && line) {
        if (command.action === 'remove') return { kind: 'remove', line };
        if (proposal && 'line' in proposal && proposal.line.id === line.id)
            return proposal;
        return {
            kind: 'review',
            line,
            dish: { quantity: command.quantity, note: command.note },
        };
    }
    if (issue) return proposal;
    if (command.action === 'edit' && proposal?.kind === 'edit' && line)
        return { ...proposal, line, savedNote: command.note };
}

function receive(state: BillState, reply: Reply): BillState {
    const { command, receipt, orders, canViewDetails } = reply;
    const snapshot = { orders, canViewDetails, verifiedThrough: orders };
    // A vanished edit still has text to recover. A removal has no meaning
    // outside the line it targeted, even when a read reveals the change.
    const previous = state.proposal;
    const proposal =
        previous?.kind === 'remove' &&
        !orders.draft.some((line) => line.id === previous.line.id)
            ? undefined
            : previous;
    const next: BillState = {
        ...state,
        snapshot,
        proposal,
        receipt,
        review: undefined,
    };

    if (isRead(command)) {
        if (state.read?.command !== command) return state;
        const resumed = orders.canOrder && !state.snapshot?.orders.canOrder;
        const checking =
            command.action === 'review-bill' &&
            !receipt.issue &&
            !orders.awaitingPayment;
        // Only an explicit check opens a review. A refresh may keep the
        // purpose of an unresolved order, never authorize a new confirmation.
        const review = checking
            ? (orders.cancellationReview ?? orders.checkoutReview ?? undefined)
            : state.order && state.review === orders.checkoutReview
              ? state.review
              : undefined;
        return {
            ...next,
            read: undefined,
            review,
            transition:
                state.transition?.command.action !== 'cancel' &&
                state.transition?.command.review === orders.checkoutReview
                    ? state.transition
                    : undefined,
            order:
                state.order?.command.action === 'discard' &&
                !orders.awaitingPayment &&
                !orders.checkoutReview
                    ? undefined
                    : state.order,
            panel: resumed ? 'menu' : state.panel,
            receipt:
                reply.refresh && !state.receipt.issue ? state.receipt : receipt,
        };
    }

    if (isOrder(command)) {
        if (state.order?.command !== command) return state;
        if (receipt.issue === 'changed') {
            // Compare with the draft sent for review, even after a refresh and Retry.
            const versions = new Map(
                state.order.draft?.map((line) => [line.id, line.version]),
            );
            const changed = orders.draft.find(
                (line) => versions.get(line.id) !== line.version,
            );
            next.receipt = { ...receipt, changedLine: changed?.id };
        }
        // A payment rejection happens before receipt lookup. It cannot settle
        // an earlier attempt whose response was lost.
        const paused =
            state.order.status === 'reconnecting' && orders.awaitingPayment;
        const checkout =
            state.review &&
            state.review === state.snapshot?.orders.checkoutReview &&
            !receipt.issue &&
            !receipt.alreadySent &&
            !orders.awaitingPayment &&
            !orders.draft.length;
        return {
            ...next,
            order: paused ? { ...state.order, status: 'failed' } : undefined,
            proposal:
                'operation' in command
                    ? savedProposal(proposal, command, orders, receipt.issue)
                    : proposal,
            panel:
                receipt.issue || !('operation' in command)
                    ? 'ticket'
                    : state.panel,
            review: checkout ? (orders.checkoutReview ?? undefined) : undefined,
        };
    }

    if (state.transition?.command !== command) return state;
    return {
        ...next,
        transition: undefined,
        panel:
            command.action === 'resume-ordering' && !receipt.issue
                ? 'menu'
                : 'ticket',
    };
}

export function billReducer(state: BillState, event: BillEvent): BillState {
    switch (event.type) {
        case 'sending':
        case 'reconnecting':
        case 'failed': {
            const { command, type } = event;
            const next: BillState = {
                ...state,
                invalidCancellation: undefined,
                panel:
                    type === 'failed' && !state.proposal
                        ? 'ticket'
                        : state.panel,
            };
            if (isRead(command)) next.read = { command, status: type };
            else if (isOrder(command)) {
                const replay =
                    type === 'sending' && state.order?.command === command;
                next.order = {
                    command,
                    status: replay ? 'reconnecting' : type,
                    draft:
                        command.action === 'send'
                            ? (state.order?.draft ??
                              state.snapshot?.orders.draft)
                            : undefined,
                };
            } else next.transition = { command, status: type };
            return next;
        }
        case 'received':
            return receive(state, event);
        case 'floor-advanced': {
            const { snapshot } = state;
            if (
                !snapshot ||
                !matchesVisit(snapshot.verifiedThrough, event.visit)
            )
                return state;
            return {
                ...state,
                snapshot: { ...snapshot, verifiedThrough: event.visit },
            };
        }
        case 'invalid-cancellation':
            return {
                ...state,
                transition: undefined,
                invalidCancellation: event.command,
            };
        case 'show':
            return { ...state, panel: event.panel, review: undefined };
        case 'filter':
            return { ...state, filters: event.filters };
        case 'propose':
            return { ...state, proposal: event.proposal };
        case 'change-dish':
            if (!state.proposal || state.proposal.kind === 'remove')
                return state;
            return {
                ...state,
                proposal: { ...state.proposal, dish: event.dish },
            };
        case 'review-change':
            if (state.proposal?.kind !== 'edit') return state;
            return {
                ...state,
                proposal: { ...state.proposal, kind: 'review' },
                panel: 'ticket',
            };
        case 'dismiss':
            return { ...state, proposal: undefined };
        case 'acknowledge-missing':
            return { ...state, proposal: undefined, order: undefined };
        case 'ordering-revoked':
            return {
                ...state,
                proposal: undefined,
                order: undefined,
                filters: initialBill.filters,
            };
    }
}
