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
type BillAction =
    | Cancellation
    | { action: 'view' }
    | {
          action: 'send' | 'discard' | 'request-payment' | 'resume-ordering';
          review: string;
      };
type ItemCommand = Item & { operation: string };
type TicketCommand = BillAction | { action: 'review-bill' };
export type Operation = Item | TicketCommand;
export type Command = ItemCommand | TicketCommand;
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
export type Receipt = {
    issue?: 'unavailable' | 'changed' | 'gone' | 'conflict' | 'bill-changed';
    alreadySent?: number;
    sent?: number;
    warnings?: string[];
};
export type OrderResult = (Orders & Receipt) | { cancelled: true };
export type OrderRequest = (
    operation: (ItemCommand | BillAction) & { bill: number },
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
    receipt: Receipt;
    panel: 'menu' | 'ticket' | 'confirm';
    invalidCancellation?: Cancellation;
    request?: Transmission<TicketCommand>;
    item?: Transmission<ItemCommand>;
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
    if (issue === 'conflict' && line && !proposal) {
        return command.action === 'remove'
            ? { kind: 'remove', line }
            : {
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
    if ('operation' in command) {
        const item = state.item;
        if (item?.command.operation !== command.operation) return state;
        // A payment rejection precedes the server's receipt lookup. On replay
        // it cannot settle an earlier attempt whose response was lost.
        const unresolved =
            item.status === 'reconnecting' && receipt.issue === 'bill-changed';
        return {
            ...state,
            snapshot,
            receipt,
            item: unresolved ? { status: 'failed', command } : undefined,
            proposal: savedProposal(
                state.proposal,
                command,
                orders,
                receipt.issue,
            ),
            panel: receipt.issue ? 'ticket' : state.panel,
        };
    }

    // A read or a signed bill action never acknowledges an item operation.
    const next = { ...state, snapshot, request: undefined, receipt };
    if (reply.refresh) {
        // A refresh invalidates a confirmation, not the user's choice of view.
        const resumed = orders.canOrder && !state.snapshot?.orders.canOrder;
        return {
            ...next,
            panel: resumed || state.panel === 'menu' ? 'menu' : 'ticket',
            receipt: state.receipt.issue ? {} : state.receipt,
        };
    }
    if (receipt.issue || receipt.alreadySent || orders.awaitingPayment)
        return { ...next, panel: 'ticket' };
    if (command.action === 'resume-ordering') return { ...next, panel: 'menu' };
    // Sending or discarding the draft continues checkout. A fresh read
    // alone never authorizes the next confirmation.
    if (command.action === 'review-bill' || state.panel === 'confirm')
        return {
            ...next,
            panel:
                command.action !== 'view' &&
                (orders.checkoutReview || orders.cancellationReview)
                    ? 'confirm'
                    : 'ticket',
        };
    return next;
}

export function billReducer(state: BillState, event: BillEvent): BillState {
    switch (event.type) {
        case 'sending':
        case 'reconnecting':
        case 'failed': {
            const { command, type } = event;
            if ('operation' in command) {
                const replay =
                    type === 'sending' &&
                    state.item?.command.operation === command.operation;
                return {
                    ...state,
                    item: { command, status: replay ? 'reconnecting' : type },
                    panel:
                        type === 'failed' && !state.proposal
                            ? 'ticket'
                            : state.panel,
                };
            }
            return {
                ...state,
                request: { command, status: type },
                invalidCancellation: undefined,
                panel: type === 'failed' ? 'ticket' : state.panel,
            };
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
                request: undefined,
                invalidCancellation: event.command,
            };
        case 'show':
            return { ...state, panel: event.panel };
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
            return { ...state, proposal: undefined, item: undefined };
        case 'ordering-revoked':
            return {
                ...state,
                proposal: undefined,
                item: undefined,
                filters: initialBill.filters,
            };
    }
}
