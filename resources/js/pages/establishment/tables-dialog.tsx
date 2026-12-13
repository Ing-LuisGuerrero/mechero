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
    queueTable,
    tableAvailability,
    tableDraft,
    unqueueTable,
} from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';
import ResourceDialog, { availability } from './resource-dialog';

export type DiningTable = {
    id: number;
    name: string;
    appliedAt: string | null;
    active: boolean;
    draftActive: boolean | null;
    queuedActive: boolean | null;
    revision: string;
};

type Review = {
    action: 'apply' | 'queue' | 'remove' | 'change' | 'discard';
    table: DiningTable;
};

const actions = {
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
        title: 'Discard this draft?',
        label: 'Discard draft',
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

function TableReview({ review }: { review: Review }) {
    const { action, table } = review;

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
            </div>
        </>
    );
}

function TableRow({
    table,
    initial,
    editable,
    disabled,
    edit,
    review,
}: {
    table: DiningTable;
    initial: boolean;
    editable: boolean;
    disabled: boolean;
    edit: (table: DiningTable) => void;
    review: (review: Review) => void;
}) {
    const queued = table.queuedActive !== null;
    const draft = table.draftActive !== null;
    const next = table.queuedActive ?? table.draftActive;
    return (
        <li className="flex flex-wrap items-center justify-between gap-2 py-3 last:pb-0">
            <div className="min-w-0 space-y-1 wrap-anywhere">
                <p className="font-semibold">{table.name}</p>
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
            {editable && (!initial || !table.appliedAt) && (
                <fieldset disabled={disabled} className="flex flex-wrap gap-2">
                    {queued && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => review({ action: 'remove', table })}
                        >
                            Remove from queue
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
                                    ? 'Discard draft'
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
                                Review
                            </Button>
                        </>
                    )}
                    {!queued && !draft && (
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
    const [editing, setEditing] = useState(false);
    const form = useForm({ name: '', draft: null as number | null });
    const { data, processing, setData } = form;
    const target: [string, string] = [restaurant, branch.slug];
    const initial = branch.initialSetup;
    const saveDraft = (
        <SaveButton
            draft
            data-test="table-draft-save"
            form="table-draft"
            processing={processing}
            disabled={!data.name.trim()}
        />
    );

    function reset() {
        form.resetAndClearErrors();
        setReview(undefined);
        setEditing(false);
    }

    function edit(table: DiningTable) {
        setData({ name: table.name, draft: table.id });
        setEditing(true);
    }

    function submit() {
        if (!editable || processing) return;
        const done = { ...options, onSuccess: reset };
        if (!review) {
            form.transform((values) => ({ revision, ...values }));
            return form.submit(tableDraft(target), done);
        }
        const { action, table } = review;
        const row: [string, string, number] = [...target, table.id];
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
                    : { label: 'Add table', open: () => setEditing(true) }
            }
            title={
                review
                    ? actions[review.action].title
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
                        {actions[review.action].label}
                    </PendingActionButton>
                ) : (
                    editing && saveDraft
                )
            }
        >
            {review ? (
                <TableReview review={review} />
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
                            <Label htmlFor="table-name">
                                {data.draft
                                    ? 'Edit draft name or number'
                                    : 'Table name or number'}
                            </Label>
                            <Input
                                id="table-name"
                                placeholder="Window 1"
                                autoFocus={editing}
                                required
                                maxLength={255}
                                readOnly={processing}
                                value={data.name}
                                aria-invalid={!!form.errors.name}
                                onChange={(event) =>
                                    setData('name', event.target.value)
                                }
                            />
                            <InputError message={form.errors.name} />
                            <p className="text-muted-foreground">
                                {initial
                                    ? 'Save a draft, then review and apply it before activation. Saving alone won’t make a table active.'
                                    : 'Next resource cutoff only. Saving a draft won’t queue or activate the table.'}
                            </p>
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
