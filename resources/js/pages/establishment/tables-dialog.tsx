import { useForm } from '@inertiajs/react';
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
import { applyTable, tableDraft } from '@/routes/establishment';
import { useProfileSubmission } from './profile-dialog';

export type DiningTable = {
    id: number;
    name: string;
    appliedAt: string | null;
    active: boolean;
};

export default function TablesDialog({
    branch,
    revision,
    editable,
    close,
}: {
    branch: { name: string; slug: string; tables: DiningTable[] };
    revision: string;
    editable: boolean;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const [review, setReview] = useState<DiningTable>();
    const form = useForm({ name: '', draft: null as number | null });
    const { data, processing, setData } = form;
    const target: [string, string] = [restaurant, branch.slug];

    function reset() {
        form.resetAndClearErrors();
        setReview(undefined);
    }

    function submit() {
        if (!editable || processing) return;
        form.transform((values) =>
            review
                ? { revision, draft: review.id, confirmed: true }
                : { revision, ...values },
        );
        form.submit(review ? applyTable(target) : tableDraft(target), {
            ...options,
            onSuccess: reset,
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden p-0">
                <DialogHeader className="max-h-[32dvh] overflow-y-auto p-5 text-left">
                    <DialogTitle>
                        {review ? 'Apply this table now?' : 'Tables'}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {branch.name} /{branch.slug}
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-4 overflow-y-auto overscroll-contain px-5 pb-5 text-sm">
                    {review ? (
                        <>
                            <div className="space-y-1 rounded-lg border bg-muted/40 p-4">
                                <p className="font-semibold wrap-anywhere">
                                    {review.name}
                                </p>
                                <p>Draft → Active table</p>
                            </div>
                            <p>
                                Applies when you confirm now. This table will
                                count toward table service. The branch stays
                                pending.
                            </p>
                        </>
                    ) : (
                        <>
                            {editable && (
                                <form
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
                                        Save a draft, then review and apply it
                                        before activation. Saving alone won’t
                                        make a table active.
                                    </p>
                                    <div className="flex flex-wrap justify-end gap-2">
                                        {data.draft && (
                                            <Button
                                                variant="outline"
                                                type="button"
                                                disabled={processing}
                                                onClick={reset}
                                            >
                                                Cancel edit
                                            </Button>
                                        )}
                                        <PendingActionButton
                                            type="submit"
                                            processing={processing}
                                            disabled={!data.name.trim()}
                                            pendingLabel="Saving"
                                            status="Saving table draft"
                                        >
                                            Save draft
                                        </PendingActionButton>
                                    </div>
                                </form>
                            )}
                            {branch.tables.length ? (
                                <ul className="divide-y border-t">
                                    {branch.tables.map((table) => (
                                        <li
                                            key={table.id}
                                            className="flex flex-wrap items-center justify-between gap-2 pt-3 not-last:pb-3"
                                        >
                                            <div className="min-w-0 wrap-anywhere">
                                                <p className="font-semibold">
                                                    {table.name}
                                                </p>
                                                <p className="text-muted-foreground">
                                                    {table.appliedAt
                                                        ? `${table.active ? 'Active' : 'Inactive'} · Applied ${table.appliedAt}`
                                                        : 'Draft · Not applied'}
                                                </p>
                                            </div>
                                            {editable && !table.appliedAt && (
                                                <div className="flex gap-2">
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        disabled={
                                                            processing ||
                                                            form.isDirty
                                                        }
                                                        onClick={() =>
                                                            setData({
                                                                name: table.name,
                                                                draft: table.id,
                                                            })
                                                        }
                                                    >
                                                        Edit draft
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={
                                                            processing ||
                                                            form.isDirty
                                                        }
                                                        onClick={() =>
                                                            setReview(table)
                                                        }
                                                    >
                                                        Review
                                                    </Button>
                                                </div>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="border-t pt-4 text-muted-foreground">
                                    No tables yet.
                                </p>
                            )}
                        </>
                    )}
                </div>
                <DialogFooter className="border-t px-5 py-3">
                    <Button
                        variant="outline"
                        disabled={processing}
                        onClick={review ? reset : close}
                    >
                        {review ? 'Cancel' : 'Done'}
                    </Button>
                    {review && (
                        <PendingActionButton
                            processing={processing}
                            pendingLabel="Applying"
                            status="Applying table"
                            onClick={submit}
                        >
                            Apply now
                        </PendingActionButton>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
