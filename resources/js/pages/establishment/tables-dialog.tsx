import { useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    applyTable,
    queueTable,
    tableAvailability,
    tableCutoff,
    tableDraft,
    unqueueTable,
} from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';

export type DiningTable = {
    id: number;
    name: string;
    appliedAt: string | null;
    active: boolean;
    draftActive: boolean | null;
    queuedActive: boolean | null;
    revision: string;
};

type Review =
    | {
          action: 'apply' | 'queue' | 'remove' | 'change' | 'discard';
          table: DiningTable;
      }
    | { action: 'cutoff'; branch: ServiceSetup };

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
    cutoff: {
        title: 'Review resource cutoff',
        label: 'Apply next-period changes',
        pending: 'Applying',
        timing: 'Confirming ends the current resource period and applies all changes below together. Drafts stay separate.',
    },
};

function availability(active: boolean) {
    return active ? 'Active' : 'Inactive';
}

function TableReview({ review }: { review: Review }) {
    const { action } = review;
    const tables =
        action === 'cutoff'
            ? review.branch.tables.filter(
                  (table) => table.queuedActive !== null,
              )
            : [review.table];
    const losesTableService =
        action === 'cutoff' &&
        review.branch.tableService &&
        !review.branch.tables.some(
            (table) => table.queuedActive ?? (table.appliedAt && table.active),
        );

    return (
        <>
            <p>{actions[action].timing}</p>
            <ul className="divide-y rounded-lg border bg-muted/40 px-4">
                {tables.map((table) => (
                    <li
                        key={table.id}
                        className="flex flex-wrap items-center justify-between gap-2 py-3"
                    >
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
                    </li>
                ))}
            </ul>
            {losesTableService && (
                <p className="rounded-lg bg-amber-50 p-3 text-amber-950 dark:bg-amber-950/50 dark:text-amber-100">
                    Table service will have no active tables. The branch stays{' '}
                    {review.branch.state}, but reactivation will require an
                    active table.
                </p>
            )}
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
    const queued = branch.tables.filter(
        (table) => table.queuedActive !== null,
    ).length;
    const saveDraft = (
        <PendingActionButton
            type="submit"
            form="table-draft"
            processing={processing}
            disabled={!data.name.trim()}
            pendingLabel="Saving"
            status="Saving table draft"
        >
            Save draft
        </PendingActionButton>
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
        if (review.action === 'cutoff') {
            form.transform(() => ({
                revision: review.branch.cutoffRevision,
                confirmed: true,
            }));
            return form.submit(tableCutoff(target), done);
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
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden p-0 sm:max-w-xl">
                <DialogHeader className="max-h-[32dvh] overflow-y-auto p-5 text-left">
                    <DialogTitle className="pr-6" aria-live="polite">
                        {review
                            ? actions[review.action].title
                            : editing
                              ? data.draft
                                  ? 'Edit draft'
                                  : 'Add table'
                              : 'Tables'}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {branch.name} /{branch.slug}
                    </DialogDescription>
                </DialogHeader>
                <div
                    key={review?.action ?? (editing ? 'edit' : 'list')}
                    className="space-y-4 overflow-y-auto overscroll-contain px-5 pb-5 text-sm"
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
                            {!editing && !initial && (
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="text-muted-foreground">
                                        <p className="font-medium text-foreground">
                                            Current period started
                                        </p>
                                        {branch.periodStartedAt}
                                    </div>
                                    {editable && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => setEditing(true)}
                                        >
                                            <Plus /> Add table
                                        </Button>
                                    )}
                                </div>
                            )}
                            {!editing && queued > 0 && (
                                <div className="rounded-lg bg-muted/60 p-3">
                                    {editable
                                        ? 'Queued for the next resource cutoff. Takes effect when the owner confirms Apply next-period changes. No cutoff has been confirmed yet.'
                                        : 'These queued changes cannot be applied because the restaurant has withdrawn.'}
                                </div>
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
                                                disabled={
                                                    processing || form.isDirty
                                                }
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
                </div>
                <DialogFooter className="border-t px-5 py-3">
                    <Button
                        variant="outline"
                        disabled={processing}
                        onClick={review || editing ? reset : close}
                    >
                        {review || editing ? 'Cancel' : 'Done'}
                    </Button>
                    {editing && editable && saveDraft}
                    {review && editable && (
                        <PendingActionButton
                            processing={processing}
                            pendingLabel={actions[review.action].pending}
                            status={`${actions[review.action].pending} table changes`}
                            onClick={submit}
                        >
                            {actions[review.action].label}
                        </PendingActionButton>
                    )}
                    {!review &&
                        !editing &&
                        editable &&
                        branch.cutoffRevision && (
                            <Button
                                onClick={() =>
                                    setReview({ action: 'cutoff', branch })
                                }
                            >
                                Review cutoff ({queued})
                            </Button>
                        )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
