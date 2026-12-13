import { useForm, usePage } from '@inertiajs/react';
import { RotateCcw, Store } from 'lucide-react';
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
import { reopen } from '@/routes/establishment';
import { useProfileSubmission } from './profile-dialog';

export type ClosedBranch = {
    name: string;
    slug: string;
    reopenedName: string;
    reopensAs: 'pending' | 'suspended';
    revision: string;
};

export default function ClosedBranches({
    branches,
}: {
    branches: ClosedBranch[];
}) {
    const { dashboard } = usePage().props;
    const [review, setReview] = useState<ClosedBranch>();
    return (
        <section aria-label="Closed branches" className="space-y-4">
            <div className="space-y-1">
                <h2 className="text-xl font-semibold">
                    Closed branches{' '}
                    <span className="ml-1 text-base font-normal text-muted-foreground">
                        {branches.length}
                    </span>
                </h2>
                <p className="text-sm text-muted-foreground">
                    These branches keep their settings, history and menu links.
                    Reopening lets you prepare a branch without starting
                    Service.
                </p>
            </div>
            <ul className="divide-y rounded-xl border bg-card">
                {branches.map((branch) => (
                    <li
                        key={branch.slug}
                        className="flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5"
                    >
                        <div className="flex min-w-0 items-center gap-3">
                            <Store className="hidden size-9 rounded-lg bg-muted p-2 text-muted-foreground sm:block" />
                            <div className="min-w-0 wrap-anywhere">
                                <h3 className="font-semibold">{branch.name}</h3>
                                <p className="text-sm text-muted-foreground">
                                    /{branch.slug}
                                </p>
                            </div>
                        </div>
                        {!dashboard!.readOnly && (
                            <Button
                                size="sm"
                                variant="outline"
                                aria-label={`Reopen branch /${branch.slug}`}
                                onClick={() => setReview(branch)}
                            >
                                <RotateCcw /> Reopen branch
                            </Button>
                        )}
                    </li>
                ))}
            </ul>
            {review && !dashboard!.readOnly && (
                <ReopenDialog
                    branch={review}
                    close={() => setReview(undefined)}
                />
            )}
        </section>
    );
}

function ReopenDialog({
    branch,
    close,
}: {
    branch: ClosedBranch;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const form = useForm({ revision: branch.revision, confirmed: true });
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 overflow-y-auto">
                <DialogHeader className="text-left">
                    <DialogTitle>Reopen branch?</DialogTitle>
                    <DialogDescription>
                        You can edit this branch again. Service and the public
                        menu stay off until you activate it separately.
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-1 rounded-lg border bg-muted/40 p-4 text-sm wrap-anywhere">
                    <p className="font-semibold">
                        {branch.name} /{branch.slug}
                    </p>
                    {branch.name !== branch.reopenedName && (
                        <p>
                            Uses the current restaurant name:{' '}
                            {branch.reopenedName}
                        </p>
                    )}
                    <p>
                        Closed →{' '}
                        {branch.reopensAs === 'pending'
                            ? 'Setup pending'
                            : 'Suspended'}
                    </p>
                </div>
                <p className="text-sm text-muted-foreground">
                    Review staff access and branch settings before activation.
                    Queued changes stay pending.
                </p>
                <DialogFooter>
                    <Button
                        variant="outline"
                        disabled={form.processing}
                        onClick={close}
                    >
                        Cancel
                    </Button>
                    <PendingActionButton
                        processing={form.processing}
                        pendingLabel="Reopening"
                        status="Reopening branch"
                        onClick={() =>
                            form.submit(
                                reopen([restaurant, branch.slug]),
                                options,
                            )
                        }
                    >
                        Reopen branch
                    </PendingActionButton>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
