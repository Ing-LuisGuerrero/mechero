import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    applyTable,
    confirmTableCapacity,
    confirmTableName,
    queueTable,
    tableAvailability,
    tableCapacityDraft,
    tableDraft,
    unqueueTable,
    unqueueTableCapacity,
    unqueueTableName,
} from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';
import ResourceDialog, {
    availability,
    capacityLabel,
    ChangeTiming,
    zoneLabel,
} from './resource-dialog';

type TableMove = { id: number | null; valid: boolean };
type CapacityChange = { people: number | null };
type Editor = 'table' | 'capacity';

export type DiningTable = {
    id: number;
    name: string;
    capacity: number | null;
    draftCapacity: CapacityChange | null;
    queuedCapacity: CapacityChange | null;
    capacityChangedAt: string | null;
    zoneId: number | null;
    draftZone: TableMove | null;
    queuedZone: TableMove | null;
    zoneChangedAt: string | null;
    draftName: string | null;
    queuedName: string | null;
    renamedAt: string | null;
    appliedAt: string | null;
    active: boolean;
    draftActive: boolean | null;
    queuedActive: boolean | null;
    revision: string;
};

type Review = {
    action: keyof typeof actions;
    table: DiningTable;
};

const actions = {
    rename: {
        title: 'Review table name',
        label: 'Apply name now',
        pending: 'Applying',
        timing: 'Only the name changes when you confirm. Availability stays the same.',
    },
    queueName: {
        title: 'Review table name',
        label: 'Queue name',
        pending: 'Queueing',
        timing: 'The current name stays in place until you confirm the next resource cutoff.',
    },
    removeName: {
        title: 'Remove the queued name?',
        label: 'Remove queued name',
        pending: 'Removing',
        timing: 'The current name and availability won’t change.',
    },
    applyCapacity: {
        title: 'Review table capacity',
        label: 'Apply capacity now',
        pending: 'Applying',
        timing: 'Capacity changes when you confirm. The branch stays pending.',
    },
    queueCapacity: {
        title: 'Review table capacity',
        label: 'Queue capacity',
        pending: 'Queueing',
        timing: 'Next resource cutoff only. The current capacity stays in place until you confirm the cutoff.',
    },
    removeCapacity: {
        title: 'Remove queued capacity?',
        label: 'Remove queued capacity',
        pending: 'Removing',
        timing: 'The current capacity won’t change.',
    },
    apply: {
        title: 'Apply this table now?',
        label: 'Apply now',
        pending: 'Applying',
        timing: 'Applies when you confirm now. The table will count toward table service. The branch stays pending.',
    },
    change: {
        title: 'Change table availability',
        label: 'Save draft',
        pending: 'Saving',
        timing: 'Next resource cutoff only. Save a draft, then review it to add it to the queue.',
    },
    discard: {
        title: 'Discard this status draft?',
        label: 'Discard status draft',
        pending: 'Discarding',
        timing: 'The table will keep its current availability.',
    },
    queue: {
        title: 'Queue this change?',
        label: 'Queue change',
        pending: 'Queueing',
        timing: 'Next resource cutoff only. Queueing keeps the current configuration unchanged.',
    },
    remove: {
        title: 'Remove from queue?',
        label: 'Remove from queue',
        pending: 'Removing',
        timing: 'This change will return to drafts. The table’s current availability won’t change.',
    },
};

function TableReview({
    review,
    initial,
    processing,
    setReview,
}: {
    review: Review;
    initial: boolean;
    processing: boolean;
    setReview: (review: Review) => void;
}) {
    const { action, table } = review;

    if (
        action === 'applyCapacity' ||
        action === 'queueCapacity' ||
        action === 'removeCapacity'
    ) {
        const removing = action === 'removeCapacity';
        const change = removing ? table.queuedCapacity! : table.draftCapacity!;
        return (
            <>
                <div className="space-y-1 rounded-lg border bg-muted/40 p-4 wrap-anywhere">
                    <p className="font-semibold">
                        {table.name} · {availability(table.active)}
                    </p>
                    <p>
                        {removing
                            ? 'Remove from queue: '
                            : `${capacityLabel(table.capacity)} → `}
                        <strong>{capacityLabel(change.people)}</strong>
                    </p>
                </div>
                <p>{actions[action].timing}</p>
                {removing ? (
                    <p>
                        {table.draftCapacity
                            ? `Your newer draft (${capacityLabel(table.draftCapacity.people)}) will stay in place.`
                            : 'The queued capacity will return to drafts.'}
                    </p>
                ) : (
                    table.queuedCapacity && (
                        <p>
                            This replaces the queued capacity of{' '}
                            {capacityLabel(table.queuedCapacity.people)}.
                        </p>
                    )
                )}
            </>
        );
    }

    if (
        action === 'rename' ||
        action === 'queueName' ||
        action === 'removeName'
    ) {
        return (
            <>
                <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-lg border bg-muted/40 p-4 wrap-anywhere">
                    <dt className="text-muted-foreground">Current</dt>
                    <dd>{table.name}</dd>
                    {table.queuedName && (
                        <>
                            <dt className="text-muted-foreground">Queued</dt>
                            <dd>{table.queuedName}</dd>
                        </>
                    )}
                    {table.draftName && (
                        <>
                            <dt className="text-muted-foreground">Draft</dt>
                            <dd className="font-semibold">{table.draftName}</dd>
                        </>
                    )}
                </dl>
                {!initial && action !== 'removeName' && (
                    <ChangeTiming
                        legend="When should the name change?"
                        disabled={processing}
                        queue={action === 'queueName'}
                        onChange={(later) =>
                            setReview({
                                action: later ? 'queueName' : 'rename',
                                table,
                            })
                        }
                    />
                )}
                <p>
                    {actions[action].timing}{' '}
                    {action === 'removeName'
                        ? table.draftName
                            ? 'Your newer draft will stay in place.'
                            : 'The queued name will return to drafts.'
                        : action === 'queueName' && table.queuedName
                          ? 'This replaces the previously queued name.'
                          : null}
                </p>
                {action === 'rename' && table.queuedName && (
                    <p className="wrap-anywhere text-amber-800 dark:text-amber-300">
                        The name “{table.queuedName}” will still replace this
                        one at the next cutoff.
                    </p>
                )}
                {table.queuedActive !== null && (
                    <p className="text-muted-foreground">
                        The status change to {availability(table.queuedActive)}{' '}
                        stays queued.
                    </p>
                )}
            </>
        );
    }

    return (
        <>
            <p>{actions[action].timing}</p>
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/40 px-4 py-3">
                <span className="min-w-0 font-medium wrap-anywhere">
                    {table.name}
                </span>
                <span className="text-muted-foreground">
                    {action === 'discard'
                        ? 'Discard draft: '
                        : action === 'remove'
                          ? 'Return to drafts: '
                          : `${table.appliedAt ? availability(table.active) : 'Not applied'} → `}
                    {availability(
                        table.queuedActive ??
                            table.draftActive ??
                            !table.active,
                    )}
                </span>
                {!table.appliedAt && (
                    <p className="w-full">
                        Capacity:{' '}
                        {capacityLabel(
                            table.queuedCapacity?.people ??
                                table.draftCapacity?.people ??
                                null,
                        )}
                    </p>
                )}
            </div>
            {table.queuedName && (
                <p className="wrap-anywhere text-muted-foreground">
                    The name “{table.queuedName}” stays queued separately.
                </p>
            )}
            {action === 'remove' && !table.appliedAt && table.queuedZone && (
                <p className="text-amber-800 dark:text-amber-300">
                    A queued zone assignment needs this table. Removing it will
                    block the cutoff until you queue the table again or remove
                    the move in Physical zones.
                </p>
            )}
        </>
    );
}

function TableRow({
    table,
    branch,
    initial,
    editable,
    disabled,
    edit,
    review,
}: {
    table: DiningTable;
    branch: ServiceSetup;
    initial: boolean;
    editable: boolean;
    disabled: boolean;
    edit: (table: DiningTable, editor?: Editor) => void;
    review: (review: Review) => void;
}) {
    const queued = table.queuedActive !== null;
    const draft = table.draftActive !== null;
    const next = table.queuedActive ?? table.draftActive;
    return (
        <li className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-4 last:pb-0">
            <div className="min-w-0 space-y-1 wrap-anywhere">
                <p className="font-semibold">{table.name}</p>
                <p>
                    Capacity:{' '}
                    {capacityLabel(
                        table.appliedAt
                            ? table.capacity
                            : (table.queuedCapacity?.people ??
                                  table.draftCapacity?.people ??
                                  null),
                    )}
                </p>
                {table.capacityChangedAt &&
                    table.capacityChangedAt !== table.appliedAt && (
                        <p className="text-xs text-muted-foreground">
                            Capacity updated {table.capacityChangedAt}
                        </p>
                    )}
                {branch.zones.length > 0 && table.appliedAt && (
                    <p className="text-muted-foreground">
                        {zoneLabel(branch, table.zoneId)}
                    </p>
                )}
                {table.queuedZone && (
                    <p>
                        Queued zone →{' '}
                        {zoneLabel(branch, table.queuedZone.id, true)}
                    </p>
                )}
                {table.renamedAt && (
                    <p className="text-xs text-muted-foreground">
                        Renamed {table.renamedAt}
                    </p>
                )}
                <p className="text-xs text-muted-foreground">
                    {table.appliedAt
                        ? `${availability(table.active)} · Applied ${table.appliedAt}`
                        : initial
                          ? 'Draft · Not applied'
                          : 'Not applied'}
                </p>
                {!initial && next !== null && (
                    <p className="text-sm font-medium">
                        {queued ? 'Queued' : 'Draft'} → {availability(next)}
                    </p>
                )}
            </div>
            {editable && (
                <fieldset
                    disabled={disabled}
                    className="flex min-w-0 flex-wrap gap-2"
                >
                    {table.appliedAt && !table.draftName && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => edit(table)}
                        >
                            Rename
                        </Button>
                    )}
                    {table.appliedAt && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => edit(table, 'capacity')}
                        >
                            Edit capacity
                        </Button>
                    )}
                    {queued && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => review({ action: 'remove', table })}
                        >
                            {table.appliedAt
                                ? 'Remove queued status'
                                : 'Remove from queue'}
                        </Button>
                    )}
                    {draft && (
                        <>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    table.appliedAt
                                        ? review({ action: 'discard', table })
                                        : edit(table)
                                }
                            >
                                {table.appliedAt
                                    ? actions.discard.label
                                    : 'Edit draft'}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    review({
                                        action: initial ? 'apply' : 'queue',
                                        table,
                                    })
                                }
                            >
                                {table.appliedAt ? 'Review status' : 'Review'}
                            </Button>
                        </>
                    )}
                    {!initial && !queued && !draft && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => review({ action: 'change', table })}
                        >
                            Change status
                        </Button>
                    )}
                </fieldset>
            )}
            {table.appliedAt && table.queuedCapacity && (
                <div className="flex w-full flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/50 px-3 py-2">
                    <p className="font-medium text-sky-800 dark:text-sky-300">
                        Queued capacity →{' '}
                        {capacityLabel(table.queuedCapacity.people)}
                    </p>
                    {editable && (
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={disabled}
                            onClick={() =>
                                review({ action: 'removeCapacity', table })
                            }
                        >
                            Remove queued capacity
                        </Button>
                    )}
                </div>
            )}
            {table.appliedAt && table.draftCapacity && (
                <div className="flex w-full flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2">
                    <p className="font-medium">
                        Draft capacity →{' '}
                        {capacityLabel(table.draftCapacity.people)}
                    </p>
                    {editable && (
                        <Button
                            size="sm"
                            disabled={disabled}
                            onClick={() =>
                                review({
                                    action: initial
                                        ? 'applyCapacity'
                                        : 'queueCapacity',
                                    table,
                                })
                            }
                        >
                            Review capacity
                        </Button>
                    )}
                </div>
            )}
            {table.queuedName && (
                <div className="flex w-full flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/50 px-3 py-2">
                    <p className="font-medium wrap-anywhere text-sky-800 dark:text-sky-300">
                        Queued name → {table.queuedName}
                    </p>
                    {editable && (
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={disabled}
                            onClick={() =>
                                review({ action: 'removeName', table })
                            }
                        >
                            Remove queued name
                        </Button>
                    )}
                </div>
            )}
            {table.draftName && (
                <div className="flex w-full flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2">
                    <p className="font-medium wrap-anywhere">
                        Draft name → {table.draftName}
                    </p>
                    {editable && (
                        <fieldset
                            className="flex min-w-0 flex-wrap gap-2"
                            disabled={disabled}
                        >
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => edit(table)}
                            >
                                Edit name
                            </Button>
                            <Button
                                size="sm"
                                onClick={() =>
                                    review({ action: 'rename', table })
                                }
                            >
                                Review name
                            </Button>
                        </fieldset>
                    )}
                </div>
            )}
        </li>
    );
}

export default function TablesDialog({
    branch,
    revision,
    editable,
    close,
}: {
    branch: ServiceSetup;
    revision: string;
    editable: boolean;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const [review, setReview] = useState<Review>();
    const [editing, setEditing] = useState<Editor>();
    const form = useForm({
        name: '',
        capacity: '',
        draft: null as number | null,
    });
    const { data, processing, setData } = form;
    const target: [string, string] = [restaurant, branch.slug];
    const initial = branch.initialSetup;
    const table = branch.tables.find((row) => row.id === data.draft);
    const capacity = editing === 'capacity' ? table : undefined;
    const rename = table?.appliedAt && !capacity ? table : undefined;
    const name = data.name.trim();
    const queuedName = name === rename?.queuedName;
    const people = data.capacity.trim();
    const sameCapacity = people === String(table?.draftCapacity?.people ?? '');
    const sameName = name === (table?.draftName ?? table?.name);
    let unchanged = sameName && sameCapacity;
    let guidance = initial
        ? 'Save a draft, then review and apply it before activation. Saving alone won’t make a table active.'
        : 'Next resource cutoff only. Saving a draft won’t queue or activate the table.';
    if (capacity) {
        const clearsDraft =
            people === String(capacity.capacity ?? '') ||
            (!!capacity.queuedCapacity &&
                people === String(capacity.queuedCapacity.people ?? ''));
        unchanged = capacity.draftCapacity ? sameCapacity : clearsDraft;
        guidance = initial
            ? 'Save a draft, then review and apply it before activation.'
            : 'Next resource cutoff only. Save a draft, then review it to queue the change.';
        if (capacity.draftCapacity && clearsDraft) {
            guidance =
                'Saving clears this draft. The current capacity and queue won’t change.';
        } else if (!people && capacity.capacity !== null) {
            guidance += ` ${capacityLabel(capacity.capacity)} → Not set.`;
        }
    }
    if (rename) {
        unchanged = sameName || (!rename.draftName && queuedName);
        guidance = initial
            ? 'Save a draft, then review and apply the name before activation.'
            : 'Save a draft, then review it to apply the name now or queue it for the next resource cutoff. Availability is separate.';
        if (rename.draftName && (name === rename.name || queuedName)) {
            guidance =
                'Saving clears this name draft. The current name and queue won’t change.';
        } else if (queuedName) {
            guidance =
                'To apply this name now, remove it from the queue and review the draft.';
        }
    }
    const saveDraft = (
        <SaveButton
            draft
            data-test="table-draft-save"
            form="table-draft"
            processing={processing}
            disabled={unchanged || !name}
        />
    );

    function reset() {
        form.resetAndClearErrors();
        setReview(undefined);
        setEditing(undefined);
    }

    function edit(table: DiningTable, editor: Editor = 'table') {
        const pending = table.draftCapacity ?? table.queuedCapacity;
        setData({
            name: table.draftName ?? table.name,
            capacity: String((pending ? pending.people : table.capacity) ?? ''),
            draft: table.id,
        });
        setEditing(editor);
    }

    function submit() {
        if (!editable || processing) return;
        const done = { ...options, onSuccess: reset };
        if (!review) {
            if (unchanged || !name) return;
            if (capacity) {
                form.transform(() => ({
                    revision: capacity.revision,
                    capacity: people,
                }));
                return form.submit(
                    tableCapacityDraft([...target, capacity.id]),
                    done,
                );
            }
            form.transform(() => ({
                revision,
                name,
                draft: data.draft,
                capacity: rename ? undefined : people,
            }));
            return form.submit(tableDraft(target), done);
        }
        const { action, table } = review;
        const row: [string, string, number] = [...target, table.id];
        if (action === 'applyCapacity' || action === 'queueCapacity') {
            form.transform(() => ({
                revision: table.revision,
                timing: action === 'applyCapacity' ? 'now' : 'cutoff',
                confirmed: true,
            }));
            return form.submit(confirmTableCapacity(row), done);
        }
        if (action === 'rename' || action === 'queueName') {
            form.transform(() => ({
                revision: table.revision,
                timing: action === 'rename' ? 'now' : 'cutoff',
                confirmed: true,
            }));
            return form.submit(confirmTableName(row), done);
        }
        if (action === 'apply') {
            form.transform(() => ({
                revision,
                draft: table.id,
                confirmed: true,
            }));
            return form.submit(applyTable(target), done);
        }
        if (action === 'change' || action === 'discard') {
            form.transform(() => ({
                revision: table.revision,
                active: action === 'change' ? !table.active : table.active,
            }));
            return form.submit(tableAvailability(row), done);
        }
        form.transform(() => ({ revision: table.revision, confirmed: true }));
        if (action === 'removeCapacity')
            return form.submit(unqueueTableCapacity(row), done);
        if (action === 'removeName')
            return form.submit(unqueueTableName(row), done);
        form.submit(
            action === 'queue' ? queueTable(row) : unqueueTable(row),
            done,
        );
    }

    return (
        <ResourceDialog
            branch={branch}
            editable={editable}
            close={close}
            cancel={review || editing ? reset : undefined}
            submission={form}
            add={
                initial
                    ? undefined
                    : { label: 'Add table', open: () => setEditing('table') }
            }
            title={
                review
                    ? actions[review.action].title
                    : capacity
                      ? 'Edit table capacity'
                      : rename
                        ? 'Rename table'
                        : editing
                          ? data.draft
                              ? 'Edit draft'
                              : 'Add table'
                          : 'Tables'
            }
            action={
                review ? (
                    <PendingActionButton
                        processing={processing}
                        pendingLabel={actions[review.action].pending}
                        status={`${actions[review.action].pending} table changes`}
                        onClick={submit}
                    >
                        {review.action === 'queueName' &&
                        review.table.queuedName
                            ? 'Replace queued name'
                            : review.action === 'queueCapacity' &&
                                review.table.queuedCapacity
                              ? 'Replace queued capacity'
                              : actions[review.action].label}
                    </PendingActionButton>
                ) : (
                    editing && saveDraft
                )
            }
        >
            {review ? (
                <TableReview
                    review={review}
                    initial={initial}
                    processing={processing}
                    setReview={setReview}
                />
            ) : (
                <>
                    {editable && (initial || editing) && (
                        <form
                            id="table-draft"
                            className="space-y-3"
                            onSubmit={(event) => {
                                event.preventDefault();
                                submit();
                            }}
                        >
                            {rename && (
                                <div className="space-y-1 rounded-lg border bg-muted/40 p-3 wrap-anywhere">
                                    <p>
                                        Current: <strong>{rename.name}</strong>
                                    </p>
                                    {rename.queuedName && (
                                        <p>Queued: {rename.queuedName}</p>
                                    )}
                                </div>
                            )}
                            {capacity ? (
                                <div className="space-y-1 rounded-lg border bg-muted/40 p-3 wrap-anywhere">
                                    <p className="font-semibold">
                                        {capacity.name} ·{' '}
                                        {availability(capacity.active)}
                                    </p>
                                    <p>
                                        Current:{' '}
                                        {capacityLabel(capacity.capacity)}
                                    </p>
                                    {capacity.queuedCapacity && (
                                        <p>
                                            Queued:{' '}
                                            {capacityLabel(
                                                capacity.queuedCapacity.people,
                                            )}
                                        </p>
                                    )}
                                </div>
                            ) : (
                                <div className="grid gap-2">
                                    <Label
                                        className="block"
                                        htmlFor="table-name"
                                    >
                                        {rename
                                            ? 'New name or number'
                                            : data.draft
                                              ? 'Edit draft name or number'
                                              : 'Table name or number'}
                                    </Label>
                                    <Input
                                        id="table-name"
                                        placeholder="Window 1"
                                        autoFocus={!!editing}
                                        required
                                        maxLength={255}
                                        readOnly={processing}
                                        value={data.name}
                                        aria-invalid={!!form.errors.name}
                                        onChange={(event) => {
                                            form.clearErrors('name');
                                            setData('name', event.target.value);
                                        }}
                                    />
                                    <InputError message={form.errors.name} />
                                </div>
                            )}
                            {!rename && (
                                <div className="grid gap-2">
                                    <Label htmlFor="table-capacity">
                                        Capacity (people)
                                    </Label>
                                    <Input
                                        id="table-capacity"
                                        inputMode="numeric"
                                        placeholder="Not set"
                                        autoFocus={!!capacity}
                                        readOnly={processing}
                                        value={data.capacity}
                                        aria-invalid={!!form.errors.capacity}
                                        aria-describedby="capacity-help"
                                        onChange={(event) => {
                                            form.clearErrors('capacity');
                                            setData(
                                                'capacity',
                                                event.target.value,
                                            );
                                        }}
                                    />
                                    {form.errors.capacity ? (
                                        <InputError
                                            id="capacity-help"
                                            role="alert"
                                            message={form.errors.capacity}
                                        />
                                    ) : (
                                        <p
                                            id="capacity-help"
                                            className="text-xs text-muted-foreground"
                                        >
                                            Optional. Enter 1–99 or leave blank
                                            for Not set.
                                        </p>
                                    )}
                                </div>
                            )}
                            <p className="text-muted-foreground">{guidance}</p>
                            {!editing && (
                                <div className="flex justify-end">
                                    {saveDraft}
                                </div>
                            )}
                        </form>
                    )}
                    {!editing &&
                        (branch.tables.length ? (
                            <ul className="divide-y border-t">
                                {branch.tables.map((table) => (
                                    <TableRow
                                        key={table.id}
                                        table={table}
                                        branch={branch}
                                        initial={initial}
                                        editable={editable}
                                        disabled={processing || form.isDirty}
                                        edit={edit}
                                        review={setReview}
                                    />
                                ))}
                            </ul>
                        ) : (
                            <p className="border-t pt-4 text-muted-foreground">
                                No tables yet.
                            </p>
                        ))}
                </>
            )}
        </ResourceDialog>
    );
}
