import { Form, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import ConfirmAccount from '@/components/confirm-account';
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
import { closePermanently } from '@/routes/establishment';
import { useProfileSubmission } from './profile-dialog';

export default function CloseBranchDialog({
    branch,
    state,
    requiresMfa,
    close,
}: {
    branch: { name: string; slug: string; closureRevision: string | null };
    state: string;
    requiresMfa: boolean;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const { currentTeam } = usePage().props;
    const title = useRef<HTMLHeadingElement>(null);
    const [recovery, setRecovery] = useState(false);
    const [processing, setProcessing] = useState(false);

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent
                className="max-h-[92dvh] grid-cols-1 overflow-y-auto overscroll-contain p-4 sm:p-6"
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    title.current?.focus();
                }}
            >
                <DialogHeader className="text-left">
                    <DialogTitle
                        ref={title}
                        tabIndex={-1}
                        className="pr-6 leading-snug outline-none"
                    >
                        Close branch permanently?
                    </DialogTitle>
                    <DialogDescription>
                        This can’t be undone. Other branches won’t change.
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-1 rounded-lg border bg-muted/40 p-3 text-sm wrap-anywhere">
                    <p className="text-muted-foreground">
                        Restaurant: {currentTeam!.name}
                    </p>
                    <p className="text-base font-semibold">
                        {branch.name === currentTeam!.name
                            ? 'Branch'
                            : branch.name}{' '}
                        /{branch.slug}
                    </p>
                    <p>{state} → Permanently closed</p>
                </div>
                <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                    <li>Service ends here, including on shared terminals.</li>
                    <li>
                        The menu link shows a closure notice. History stays on
                        record.
                    </li>
                    <li>
                        New roles can’t name this branch. Update any pending
                        invitations or reactivations that do.
                    </li>
                </ul>
                <Form
                    {...closePermanently.form([restaurant, branch.slug])}
                    headers={options.headers}
                    options={{ preserveScroll: options.preserveScroll }}
                    onError={options.onError}
                    onSuccess={close}
                    onStart={() => setProcessing(true)}
                    onFinish={() => setProcessing(false)}
                    resetOnError
                    className="space-y-4"
                >
                    {({ errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="revision"
                                value={branch.closureRevision ?? ''}
                            />
                            <ConfirmAccount
                                requiresMfa={requiresMfa}
                                processing={processing}
                                recovery={recovery}
                                setRecovery={setRecovery}
                            />
                            <label className="flex items-start gap-2 text-sm font-medium">
                                <input
                                    className="mt-0.5 size-4 shrink-0 accent-primary"
                                    type="checkbox"
                                    name="confirmed"
                                    required
                                    disabled={processing}
                                />
                                I understand this branch cannot reopen.
                            </label>
                            {Object.values(errors)[0] && (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {Object.values(errors)[0]}
                                </p>
                            )}
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={processing}
                                    onClick={close}
                                >
                                    Cancel
                                </Button>
                                <PendingActionButton
                                    type="submit"
                                    variant="destructive"
                                    processing={processing}
                                    pendingLabel="Closing"
                                    status="Closing branch permanently"
                                >
                                    Close branch permanently
                                </PendingActionButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
