import { useForm, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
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
import { resourceCutoff } from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';

export type AreaSettings = { name: string; active: boolean };

export type WorkArea = {
    id: number;
    effective: AreaSettings | null;
    draft: AreaSettings | null;
    queued: AreaSettings | null;
    appliedAt: string | null;
    revision: string;
};

export function availability(active: boolean) {
    return active ? 'Active' : 'Inactive';
}

export function areaLabel(settings: AreaSettings | null) {
    return settings
        ? `${settings.name} · ${availability(settings.active)}`
        : 'Not applied';
}

function CutoffReview({ branch }: { branch: ServiceSetup }) {
    const tables = branch.tables.filter((table) => table.queuedActive !== null);
    const areas = branch.workAreas.filter((area) => area.queued);
    const losesTableService =
        branch.tableService &&
        branch.tables.some((table) => table.appliedAt && table.active) &&
        !branch.tables.some(
            (table) => table.queuedActive ?? (table.appliedAt && table.active),
        );

    return (
        <>
            <p>
                Confirming ends the current resource period and applies all
                changes below together. Drafts stay separate.
            </p>
            <ul className="divide-y rounded-lg border bg-muted/40 px-4 wrap-anywhere">
                {tables.map((table) => (
                    <li
                        key={`table-${table.id}`}
                        className="flex flex-wrap justify-between gap-2 py-3"
                    >
                        <span className="font-medium">
                            Table · {table.name}
                        </span>
                        <span className="text-muted-foreground">
                            {table.appliedAt
                                ? availability(table.active)
                                : 'Not applied'}{' '}
                            → {availability(table.queuedActive!)}
                        </span>
                    </li>
                ))}
                {areas.map((area) => (
                    <li key={area.id} className="space-y-1 py-3">
                        <p className="font-medium">Work area #{area.id}</p>
                        <p>
                            {areaLabel(area.effective)} →{' '}
                            {areaLabel(area.queued)}
                        </p>
                    </li>
                ))}
            </ul>
            {losesTableService && (
                <p className="rounded-lg bg-amber-50 p-3 text-amber-950 dark:bg-amber-950/50 dark:text-amber-100">
                    Table service will have no active tables. The branch stays{' '}
                    {branch.state}, but reactivation will require an active
                    table.
                </p>
            )}
        </>
    );
}

export default function ResourceDialog({
    branch,
    title,
    editable,
    close,
    cancel,
    submission,
    add,
    action,
    children,
}: {
    branch: ServiceSetup;
    title: string;
    editable: boolean;
    close: () => void;
    cancel?: () => void;
    submission: { processing: boolean; wasSuccessful: boolean };
    add?: { label: string; open: () => void };
    action?: ReactNode;
    children: ReactNode;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const [review, setReview] = useState<ServiceSetup>();
    const form = useForm({});
    const busy = submission.processing || form.processing;
    const result = usePage().flash.resourceResult;
    const listing = !review && !cancel;
    const tables = branch.tables.filter(
        (table) => table.queuedActive !== null,
    ).length;
    const areas = branch.workAreas.filter((area) => area.queued).length;
    const count = tables + areas;
    const heading = review ? 'Review resource cutoff' : title;

    function apply() {
        if (!review || busy || !editable) return;
        form.transform(() => ({
            revision: review.cutoffRevision,
            confirmed: true,
        }));
        form.submit(resourceCutoff([restaurant, review.slug]), {
            ...options,
            onSuccess: () => setReview(undefined),
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden p-0 sm:max-w-xl">
                <DialogHeader className="max-h-[32dvh] overflow-y-auto p-5 text-left">
                    <DialogTitle className="pr-6" aria-live="polite">
                        {heading}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {branch.name} /{branch.slug}
                    </DialogDescription>
                    {listing &&
                        (submission.wasSuccessful || form.wasSuccessful) &&
                        typeof result === 'string' && (
                            <p
                                role="status"
                                className="text-sm font-medium wrap-anywhere text-emerald-800 dark:text-emerald-300"
                            >
                                {result}
                            </p>
                        )}
                </DialogHeader>
                <div
                    key={heading}
                    className="space-y-4 overflow-y-auto overscroll-contain px-5 pb-5 text-sm"
                >
                    {listing && (branch.periodStartedAt || add) && (
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            {branch.periodStartedAt && (
                                <div className="text-muted-foreground">
                                    <p className="font-medium text-foreground">
                                        Current period started
                                    </p>
                                    {branch.periodStartedAt}
                                </div>
                            )}
                            {editable && add && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={add.open}
                                >
                                    <Plus /> {add.label}
                                </Button>
                            )}
                        </div>
                    )}
                    {listing && count > 0 && (
                        <div className="space-y-1 rounded-lg bg-muted/60 p-3 text-muted-foreground">
                            <p className="font-medium text-foreground">
                                {[
                                    tables &&
                                        `${tables} ${tables === 1 ? 'table' : 'tables'}`,
                                    areas &&
                                        `${areas} work ${areas === 1 ? 'area' : 'areas'}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                            {editable
                                ? 'Queued for the next resource cutoff. Takes effect when the owner confirms Apply next-period changes. No cutoff has been confirmed yet.'
                                : 'These queued changes cannot be applied because the restaurant has withdrawn.'}
                        </div>
                    )}
                    {review ? <CutoffReview branch={review} /> : children}
                </div>
                <DialogFooter className="border-t px-5 py-3">
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={
                            review
                                ? () => setReview(undefined)
                                : (cancel ?? close)
                        }
                    >
                        {listing ? 'Done' : 'Cancel'}
                    </Button>
                    {editable && !review && action}
                    {editable && listing && branch.cutoffRevision && (
                        <Button onClick={() => setReview(branch)}>
                            Review cutoff ({count})
                        </Button>
                    )}
                    {editable && review && (
                        <PendingActionButton
                            processing={form.processing}
                            pendingLabel="Applying"
                            status="Applying all queued resource changes"
                            onClick={apply}
                        >
                            Apply next-period changes
                        </PendingActionButton>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
