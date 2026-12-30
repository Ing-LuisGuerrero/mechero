export type Product = {
    id: number;
    name: string;
    price: string;
    category: string;
    description?: string;
};

// Identifies what is visible, never a price to submit to the server.
export function offerKey(product: Product, currency: string | null) {
    return JSON.stringify([
        product.id,
        product.name,
        product.category,
        product.description,
        product.price,
        currency,
    ]);
}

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
type Change = { line: number; version: number } & (
    | { action: 'remove' }
    | ({ action: 'edit' } & Dish)
);
export const cancellationReasons = [
    ['opened-by-mistake', 'Opened by mistake'],
    ['guests-left-before-ordering', 'Guests left before ordering'],
    ['duplicate-seating', 'Duplicate seating'],
    ['other', 'Other'],
] as const;
type CancellationReason = (typeof cancellationReasons)[number][0];
export type CancellationForm = { reason?: CancellationReason; note: string };
type Cancellation = {
    action: 'cancel';
    review: string;
    reason: CancellationReason;
    note: string | null;
};
type Item = Change | ({ action: 'add'; product: number } & Dish);
type ItemCommand = Item & { operation: string };
type Evidence = { facts: string; cancellation?: string };
type Read =
    | { action: 'view'; acknowledge?: Evidence }
    | { action: 'review-bill'; displayed: Evidence };
type RoundCommand = { action: 'send' | 'discard'; review: string };
type BillCommand =
    | Cancellation
    | { action: 'request-payment' | 'resume-ordering'; review: string };
type OrderCommand = ItemCommand | RoundCommand;
type Operation = Item | RoundCommand | BillCommand | Read;
export type Command = OrderCommand | BillCommand | Read;
export type Bill = {
    canOrder: boolean;
    seatingVersion: number;
    guests: number;
    awaitingPayment: boolean;
};
export type Orders = Bill & {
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
    operation: (OrderCommand | BillCommand | { action: 'view' }) & {
        bill: number;
    },
    signal: AbortSignal,
    automaticRetry: boolean,
) => Promise<OrderResult>;

export function matchesVisit(ticket: Bill, visit: Bill) {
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
    generation: number;
    // Consecutive floor updates can advance without changing the signed ticket.
    verifiedThrough: Bill;
};
export type BillState = {
    bill?: number;
    generation: number;
    snapshot?: Snapshot;
    receipt: Receipt & { changedLine?: number };
    panel: 'menu' | 'ticket';
    // The signed review the waiter chose to resolve, including through retries.
    review?: string;
    reviewRequired?: boolean;
    interruptedReview?: Evidence;
    cancellation: CancellationForm;
    invalidCancellation?: Cancellation;
    // One request runs at a time. A read or a payment transition can run
    // while an earlier order still needs its own receipt.
    read?: Transmission<Read>;
    transition?: Transmission<BillCommand>;
    order?: Transmission<OrderCommand> & { draft?: Line[] };
    proposal?: Proposal;
    filters: { category: string; search: string };
};

export const initialBill: BillState = {
    generation: 0,
    receipt: {},
    panel: 'menu',
    cancellation: { note: '' },
    filters: { category: '', search: '' },
};

type Reply = {
    type: 'received';
    command: Command;
    generation: number;
    orders: Orders;
    canViewDetails: boolean;
    receipt: Receipt;
    refresh: boolean;
};
export type BillEvent =
    | { type: 'select'; bill?: number }
    | { type: 'sending' | 'reconnecting' | 'failed'; command: Command }
    | Reply
    | { type: 'floor-advanced'; visit: Bill; table: string }
    | { type: 'suspend' }
    | { type: 'change-cancellation'; form: CancellationForm }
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

// A review identifies the contents of a round or checkout, not its price.
// An item retry keeps its original operation, even if the line has moved on.
function identity(intent: Operation | Command) {
    if ('operation' in intent) return `retry:${intent.operation}`;
    if ('review' in intent) return `${intent.action}:${intent.review}`;
    if ('line' in intent)
        return `${intent.action}:${intent.line}:${intent.version}`;
    if (intent.action === 'add') return `add:${intent.product}`;
    return intent.action;
}

export type BillAction<T extends Operation | Command = Operation | Command> = {
    id: string;
    intent: T;
    label: string;
    hold?: number;
    disabled?: boolean;
};

const hold: Partial<Record<Operation['action'], number>> = {
    send: 800,
    'request-payment': 800,
    discard: 1200,
    remove: 1200,
    cancel: 1200,
};

function action<T extends Operation | Command>(
    intent: T,
    label: string,
    evidence = '',
): BillAction<T> {
    return {
        id: `${identity(intent)}:${evidence}`,
        intent,
        label,
        hold: hold[intent.action],
    };
}

function canDiscard(orders: Orders, review: string) {
    return (
        orders.canOrder &&
        !orders.awaitingPayment &&
        orders.draft.length > 0 &&
        orders.checkoutReview === review
    );
}

function recoveryAction(command: OrderCommand | BillCommand, orders: Orders) {
    if (command.action === 'cancel')
        return action({ action: 'view' }, 'Check bill', identity(command));
    if (isOrder(command) && !orders.canOrder) return;
    if (command.action === 'discard' && !canDiscard(orders, command.review))
        return;
    const labels = {
        add: 'Retry add',
        edit: 'Retry edit',
        remove: 'Retry removal',
        send: 'Retry send',
        discard: 'Retry discard',
        'request-payment': 'Retry bill request',
        'resume-ordering': 'Retry resume',
    };
    return action(command, labels[command.action], 'retry');
}

export type RowActions = {
    decrease?: BillAction;
    increase?: BillAction;
    remove: BillAction;
};

function evidence(
    ticket: Orders,
    table = ticket.tableName,
    guests = ticket.guests,
): Evidence {
    // A newer floor can already show the corrected count or name. In that
    // case the old cancellation token no longer describes the displayed facts.
    return {
        facts: JSON.stringify([
            ticket.review,
            ticket.checkoutReview,
            ticket.awaitingPayment,
            ticket.cancellationReview && [table, guests],
        ]),
        cancellation:
            table === ticket.tableName && guests === ticket.guests
                ? ticket.cancellationReview
                : undefined,
    };
}

// Only one layer can supply commands. In particular, neither a pending item
// nor its editor can offer a write through a bill review.
type BillLayer =
    | { kind: 'read'; choice: BillAction<Read>; failed: boolean }
    | { kind: 'review'; choice: BillAction<{ action: 'view' }> }
    | { kind: 'conflict'; choice: BillAction<Change> }
    | { kind: 'missing' }
    | { kind: 'recovery'; choice: BillAction }
    | {
          kind: 'cancel';
          id: string;
          choice?: BillAction<Cancellation>;
          error: string;
      }
    | {
          kind: 'editor';
          id: string;
          review?: boolean;
          retry?: BillAction;
          add?: BillAction;
          save?: BillAction;
      }
    | {
          kind: 'work';
          quick: Map<number, BillAction>;
          rows: Map<number, RowActions>;
          refresh?: BillAction<Read>;
          footer: BillAction[];
          confirming: boolean;
      };

// The parent keys this state by session, branch and visit. Only the target
// and its evidence need to distinguish decisions within that lifetime.
export function billActions(
    state: BillState,
    visit: Bill,
    table: string,
    canViewDetails: boolean,
) {
    const { snapshot, order, proposal } = state;
    // A stale ticket is safe to display only under the same projection.
    const displayable =
        !!snapshot &&
        snapshot.canViewDetails === canViewDetails &&
        snapshot.orders.canOrder === visit.canOrder;
    const stale =
        !!snapshot &&
        (snapshot.generation !== state.generation ||
            !displayable ||
            !matchesVisit(snapshot.verifiedThrough, visit));
    const orders = snapshot?.orders;
    const attempt = state.transition ?? order;
    const task = state.read ?? attempt;
    const tableChanged =
        orders?.cancellationReview !== undefined &&
        (orders.guests !== visit.guests || orders.tableName !== table);
    const issue =
        state.reviewRequired || (state.review && tableChanged)
            ? 'bill-changed'
            : state.receipt.issue;
    const original = proposal && 'line' in proposal ? proposal.line : undefined;
    const saved = orders?.canOrder
        ? orders.draft.find((line) => line.id === original?.id)
        : undefined;
    const adding = proposal?.kind === 'add' ? proposal.product : undefined;
    const product =
        orders?.menu.find(
            (p) => p.id === (adding?.id ?? original?.product_id),
        ) ?? (order ? adding : undefined);

    const choices: BillAction[] = [];
    function offer<T extends BillAction>(choice: T) {
        if (!choice.disabled) choices.push(choice);
        return choice;
    }
    function decide(ticket: Orders): BillLayer {
        const { canOrder, checkoutReview: review, cancellationReview } = ticket;
        if (issue === 'bill-changed') {
            const acknowledge = evidence(ticket, table, visit.guests);
            return {
                kind: 'review',
                choice: offer(
                    action(
                        { action: 'view', acknowledge },
                        'Review changes',
                        JSON.stringify(acknowledge),
                    ),
                ),
            };
        }

        // An unanswered attempt owns its original operation, even if a read
        // already sees the result of that operation on the line.
        const retry =
            attempt?.status === 'failed'
                ? recoveryAction(attempt.command, ticket)
                : undefined;
        if (canOrder && proposal) {
            if (original ? !saved : !product) return { kind: 'missing' };
            if (
                !order &&
                saved &&
                (proposal.kind === 'remove' || proposal.kind === 'review')
            ) {
                const target = { line: saved.id, version: saved.version };
                const choice =
                    proposal.kind === 'remove'
                        ? action(
                              { action: 'remove', ...target },
                              `Remove ${saved.quantity} × ${saved.name}`,
                          )
                        : action(
                              { action: 'edit', ...target, ...proposal.dish },
                              'Use proposed change',
                          );
                return { kind: 'conflict', choice: offer(choice) };
            }
            if (proposal.kind === 'add' || proposal.kind === 'edit') {
                if (retry)
                    return {
                        kind: 'editor',
                        id: retry.id,
                        retry: offer(retry),
                    };
                const { dish } = proposal;
                if (proposal.kind === 'add' && product) {
                    const id = offerKey(product, ticket.currency);
                    const add = dish.quantity
                        ? offer(
                              action(
                                  {
                                      action: 'add',
                                      product: product.id,
                                      ...dish,
                                  },
                                  'Add to unsent',
                                  id,
                              ),
                          )
                        : undefined;
                    return { kind: 'editor', id, add };
                }
                if (proposal.kind === 'edit' && saved) {
                    if (saved.version !== proposal.line.version) {
                        return {
                            kind: 'editor',
                            id: `review:${saved.id}:${saved.version}`,
                            review: true,
                        };
                    }
                    const changed =
                        dish.quantity !== saved.quantity ||
                        (dish.note !== proposal.savedNote &&
                            (dish.note?.trim() || null) !== saved.note);
                    const save =
                        changed && dish.quantity
                            ? offer(
                                  action(
                                      {
                                          action: 'edit',
                                          line: saved.id,
                                          version: saved.version,
                                          ...dish,
                                      },
                                      'Save',
                                  ),
                              )
                            : undefined;
                    return { kind: 'editor', id: `done:${saved.id}`, save };
                }
            }
        }
        if (retry) return { kind: 'recovery', choice: offer(retry) };

        const confirming = !!state.review;
        if (confirming && cancellationReview) {
            const { reason, note } = state.cancellation;
            const other = reason === 'other';
            // Match BillCancellationReason::acceptsNote, including braille and musical blanks.
            const unsupported = other && note.includes('\0');
            const blank =
                other &&
                !/[^\s\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}\u2800\u{1D159}]/u.test(
                    note,
                );
            const error = state.invalidCancellation
                ? 'Check the cancellation reason and note, then try again.'
                : unsupported
                  ? 'This note contains an unsupported character. Retype it to continue.'
                  : blank && note
                    ? 'Enter a note with visible text.'
                    : '';
            const choice =
                reason && !unsupported && !blank
                    ? offer(
                          action(
                              {
                                  action: 'cancel',
                                  review: cancellationReview,
                                  reason,
                                  note: other ? note.trim() : null,
                              },
                              'Confirm cancellation',
                          ),
                      )
                    : undefined;
            return {
                kind: 'cancel',
                id: `cancel:${cancellationReview}`,
                choice,
                error,
            };
        }

        const quick = new Map<number, BillAction>();
        const rows = new Map<number, RowActions>();
        const footer: BillAction[] = [];
        if (canOrder && state.panel === 'menu' && !confirming) {
            for (const item of ticket.menu) {
                quick.set(
                    item.id,
                    offer(
                        action(
                            {
                                action: 'add',
                                product: item.id,
                                quantity: 1,
                                note: null,
                            },
                            'Quick add',
                            offerKey(item, ticket.currency),
                        ),
                    ),
                );
            }
            return { kind: 'work', quick, rows, footer, confirming };
        }
        if (canOrder && ticket.draft.length) {
            if (!confirming)
                for (const item of ticket.draft) {
                    const target = { line: item.id, version: item.version };
                    const adjust = (quantity: number) =>
                        offer(
                            action(
                                {
                                    action: 'edit',
                                    ...target,
                                    quantity,
                                    note: item.note,
                                },
                                'Adjust quantity',
                            ),
                        );
                    rows.set(item.id, {
                        decrease:
                            item.quantity > 1
                                ? adjust(item.quantity - 1)
                                : undefined,
                        increase:
                            item.quantity < 9999
                                ? adjust(item.quantity + 1)
                                : undefined,
                        remove: offer(
                            action({ action: 'remove', ...target }, 'Remove'),
                        ),
                    });
                }
            footer.push(
                offer({
                    ...action(
                        { action: 'send', review: ticket.review },
                        'Send to preparation',
                    ),
                    disabled: ticket.draft.some((line) => !line.available),
                }),
            );
        }
        if (cancellationReview) {
            footer.push(
                offer(
                    action(
                        {
                            action: 'review-bill',
                            displayed: evidence(ticket, table, visit.guests),
                        },
                        'Cancel bill',
                        JSON.stringify([
                            cancellationReview,
                            table,
                            visit.guests,
                        ]),
                    ),
                ),
            );
        } else if (review) {
            if (ticket.awaitingPayment)
                footer.push(
                    offer(
                        action(
                            { action: 'resume-ordering', review },
                            'Resume ordering',
                        ),
                    ),
                );
            else if (!confirming)
                footer.push(
                    offer(
                        action(
                            {
                                action: 'review-bill',
                                displayed: evidence(ticket),
                            },
                            'Guest requested bill',
                            review,
                        ),
                    ),
                );
            else if (!ticket.draft.length)
                footer.push(
                    offer(
                        action(
                            { action: 'request-payment', review },
                            'Confirm bill request',
                        ),
                    ),
                );
            else if (canDiscard(ticket, review))
                footer.push(
                    offer(
                        action(
                            { action: 'discard', review },
                            'Discard unsent items',
                        ),
                    ),
                );
        }
        const refresh = !confirming
            ? offer(action({ action: 'view' }, 'Refresh bill', 'refresh'))
            : undefined;
        return { kind: 'work', quick, rows, footer, refresh, confirming };
    }

    // Keep the existing editor mounted under a passive read. Only the active
    // layer can authorize anything, including automatic saves and reconnects.
    const behind = orders && decide(orders);
    const failedRead =
        state.read?.status === 'failed' ? state.read.command : undefined;
    const decision: BillLayer =
        !behind || stale || failedRead
            ? {
                  kind: 'read',
                  failed: !!failedRead,
                  choice: action(
                      !stale && failedRead?.action === 'review-bill'
                          ? failedRead
                          : { action: 'view' },
                      'Reload bill',
                      failedRead ? 'reload' : 'load',
                  ),
              }
            : behind;
    const layer = stale ? behind : decision;
    const recovery =
        decision.kind === 'recovery' ||
        (decision.kind === 'read' && decision.failed)
            ? decision.choice
            : decision.kind === 'editor'
              ? decision.retry
              : undefined;
    const reconnect =
        recovery &&
        (decision.kind === 'read' ||
            recovery.intent.action === 'add' ||
            recovery.intent.action === 'edit');
    const footer =
        layer?.kind === 'review'
            ? [layer.choice]
            : layer?.kind === 'work'
              ? layer.footer
              : [];
    const available = decision.kind === 'read' ? [decision.choice] : choices;
    function permits(captured: BillAction) {
        if (task && task.status !== 'failed') return false;
        return available.some(
            (choice) =>
                choice.id === captured.id &&
                JSON.stringify(choice.intent) ===
                    JSON.stringify(captured.intent),
        );
    }
    return {
        decision,
        layer,
        displayable,
        stale,
        task,
        recovery,
        reconnect,
        permits,
        canEditGuests:
            decision.kind === 'work' && !decision.confirming && !task,
        issue,
        reviewChanges: layer?.kind === 'review',
        confirming:
            layer?.kind === 'cancel' ||
            (layer?.kind === 'work' && layer.confirming),
        cancellation: layer?.kind === 'cancel' ? layer : undefined,
        original,
        saved,
        product,
        conflict: layer?.kind === 'conflict' ? layer.choice : undefined,
        editor: layer?.kind === 'editor' ? layer : undefined,
        // The first menu opens directly from the floor. Regaining access to
        // ordering on this visit replaces controls such as Resume ordering.
        menuGuard: {
            identity: visit.canOrder ? 'menu' : 'locked',
            guardOnMount: false,
        },
        footer,
        footerId: footer.map((choice) => choice.id).join('|'),
    };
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
    const { command, receipt, orders, canViewDetails, generation } = reply;
    const snapshot = {
        orders,
        canViewDetails,
        generation,
        verifiedThrough: orders,
    };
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
        cancellation: initialBill.cancellation,
        review: undefined,
    };

    if (isRead(command)) {
        if (state.read?.command !== command) return state;
        const prior = state.snapshot?.orders;
        const resumed = orders.canOrder && !prior?.canOrder;
        const checking =
            command.action === 'review-bill' &&
            !receipt.issue &&
            !orders.awaitingPayment;
        // A read can disprove a discard, never confirm it. A send still needs
        // its original receipt, even when the draft is now empty.
        const expiredDiscard =
            state.order?.command.action === 'discard' &&
            !canDiscard(orders, state.order.command.review);
        const current =
            orders.cancellationReview ?? orders.checkoutReview ?? undefined;
        const keepReview =
            !state.transition &&
            (reply.refresh || !!state.order) &&
            state.review === current;
        // Entering a payment pause replaces the entire set of actions. Within
        // the same phase, even an unchanged total can hide a new decision.
        const samePhase = prior?.awaitingPayment === orders.awaitingPayment;
        const expected =
            state.transition?.command.review ??
            (prior?.awaitingPayment
                ? prior.checkoutReview
                : reply.refresh && !state.order
                  ? state.review
                  : undefined);
        const displayed =
            command.action === 'view'
                ? (command.acknowledge ?? state.interruptedReview)
                : command.displayed;
        const changed =
            expiredDiscard ||
            (samePhase && !!expected && expected !== current) ||
            (displayed &&
                (displayed.facts !== evidence(orders).facts ||
                    (displayed.cancellation &&
                        displayed.cancellation !==
                            orders.cancellationReview))) ||
            (state.reviewRequired &&
                !(command.action === 'view' && command.acknowledge));
        return {
            ...next,
            reviewRequired: !!changed,
            interruptedReview: undefined,
            read: undefined,
            cancellation:
                keepReview && !changed
                    ? state.cancellation
                    : initialBill.cancellation,
            review: !changed && (checking || keepReview) ? current : undefined,
            transition:
                state.transition?.command.action !== 'cancel' &&
                state.transition?.command.review === orders.checkoutReview
                    ? state.transition
                    : undefined,
            order: expiredDiscard ? undefined : state.order,
            panel: changed ? 'ticket' : resumed ? 'menu' : state.panel,
            receipt:
                reply.refresh && !state.receipt.issue ? state.receipt : receipt,
        };
    }

    // A payment pause rejects unrelated writes before looking up receipts.
    // Only a rejected Resume disputed the paused review itself.
    if (
        orders.awaitingPayment &&
        command.action !== 'resume-ordering' &&
        receipt.issue === 'bill-changed'
    )
        next.receipt = {};
    next.reviewRequired = next.receipt.issue === 'bill-changed';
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
            command.action !== 'discard' &&
            state.order.status === 'reconnecting' &&
            orders.awaitingPayment;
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
            command.action === 'resume-ordering' && orders.canOrder
                ? 'menu'
                : 'ticket',
    };
}

export function billReducer(state: BillState, event: BillEvent): BillState {
    switch (event.type) {
        case 'select':
            return { ...initialBill, bill: event.bill };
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
        case 'suspend':
            return {
                ...state,
                // Preserve the comparison, never permission to confirm on return.
                interruptedReview:
                    state.read?.command.action === 'review-bill'
                        ? state.read.command.displayed
                        : state.interruptedReview,
                read: undefined,
                generation: state.generation + 1,
            };
        case 'floor-advanced': {
            const { snapshot } = state;
            if (!snapshot) return state;
            const invalid =
                state.review &&
                snapshot.orders.cancellationReview &&
                (event.table !== snapshot.orders.tableName ||
                    event.visit.guests !== snapshot.orders.guests);
            const advance =
                snapshot.verifiedThrough.seatingVersion <
                    event.visit.seatingVersion &&
                matchesVisit(snapshot.verifiedThrough, event.visit);
            if (!advance && !invalid) return state;
            return {
                ...state,
                ...(invalid && {
                    reviewRequired: true,
                    review: undefined,
                    cancellation: initialBill.cancellation,
                    invalidCancellation: undefined,
                }),
                snapshot: advance
                    ? { ...snapshot, verifiedThrough: event.visit }
                    : snapshot,
            };
        }
        case 'change-cancellation':
            return {
                ...state,
                cancellation: event.form,
                invalidCancellation: undefined,
            };
        case 'invalid-cancellation':
            return {
                ...state,
                transition: undefined,
                invalidCancellation: event.command,
            };
        case 'show':
            return {
                ...state,
                panel: event.panel,
                review: undefined,
                cancellation: initialBill.cancellation,
                invalidCancellation: undefined,
            };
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
