import { Form, usePage } from '@inertiajs/react';
import { type ReactNode, useRef, useState } from 'react';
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
import {
    close as closeBranch,
    reactivate,
    withdraw,
} from '@/routes/establishment';
import { useProfileSubmission } from './profile-dialog';

export function CloseBranchDialog({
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
    const { currentTeam } = usePage().props;
    return (
        <AvailabilityDialog
            target={{ action: 'close', slug: branch.slug }}
            revision={branch.closureRevision ?? ''}
            requiresMfa={requiresMfa}
            close={close}
        >
            <div className="space-y-1 rounded-lg border bg-muted/40 p-3 text-sm wrap-anywhere">
                <p className="text-muted-foreground">
                    Restaurant: {currentTeam!.name}
                </p>
                <p className="text-base font-semibold">
                    {branch.name === currentTeam!.name ? 'Branch' : branch.name}{' '}
                    /{branch.slug}
                </p>
                <p>{state} → Closed</p>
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
        </AvailabilityDialog>
    );
}

const actions = {
    close: {
        label: 'Close branch',
        pending: 'Closing',
        description:
            'You can reopen this branch at any time. Other branches won’t change.',
        confirmation: 'I understand Service will stop at this branch.',
    },
    withdraw: {
        label: 'Withdraw restaurant',
        pending: 'Withdrawing',
        description:
            'Service stops at every branch, shared terminals lock and customers see an unavailable notice instead of the menu.',
        confirmation:
            'I understand this stops Service at all branches and cancels pending offers.',
    },
    reactivate: {
        label: 'Reactivate restaurant',
        pending: 'Reactivating',
        description:
            'You can edit settings and grant access again. Service and public menus stay off until you review staff access and activate each branch.',
        confirmation:
            'I reviewed the current staff and their access. No branch will open yet.',
    },
};

export function AvailabilityDialog({
    target,
    revision,
    requiresMfa,
    close,
    children,
}: {
    target:
        | { action: 'close'; slug: string }
        | { action: 'withdraw' | 'reactivate' };
    revision: string;
    requiresMfa: boolean;
    close: () => void;
    children: ReactNode;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const { label, description, pending, confirmation } =
        actions[target.action];
    const form =
        target.action === 'close'
            ? closeBranch.form([restaurant, target.slug])
            : target.action === 'withdraw'
              ? withdraw.form(restaurant)
              : reactivate.form(restaurant);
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
                className="max-h-[92dvh] grid-cols-1 overflow-y-auto overscroll-contain p-4 sm:max-w-xl sm:p-6"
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
                        {label}?
                    </DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                {children}
                <Form
                    {...form}
                    headers={options.headers}
                    options={{
                        preserveScroll: (page) =>
                            options.preserveScroll(page) &&
                            (target.action === 'close' ||
                                Object.keys(page.props.errors).length > 0),
                    }}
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
                                value={revision}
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
                                {confirmation}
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
                                    variant={
                                        target.action === 'reactivate'
                                            ? 'default'
                                            : 'destructive'
                                    }
                                    processing={processing}
                                    pendingLabel={pending}
                                    status={`${pending} ${target.action === 'close' ? 'branch' : 'restaurant'}`}
                                >
                                    {label}
                                </PendingActionButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
