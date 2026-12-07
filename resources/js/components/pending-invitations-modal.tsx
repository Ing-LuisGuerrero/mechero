import { router } from '@inertiajs/react';
import { useState } from 'react';
import TeamInvitationController from '@/actions/App/Http/Controllers/Teams/TeamInvitationController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import type { DashboardInvitation } from '@/types';

const responses = {
    decline: { label: 'Decline', pending: 'Declining', variant: 'secondary' },
    accept: { label: 'Accept', pending: 'Accepting', variant: 'default' },
} as const;

type ResponseAction = keyof typeof responses;

type Props = {
    invitations: DashboardInvitation[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export default function PendingInvitationsModal({
    invitations,
    open,
    onOpenChange,
}: Props) {
    const [pending, setPending] = useState<{
        invitation: DashboardInvitation;
        action: ResponseAction;
    } | null>(null);

    const respond = (
        invitation: DashboardInvitation,
        action: ResponseAction,
    ) => {
        router.visit(TeamInvitationController[action](invitation), {
            onStart: () => setPending({ invitation, action }),
            onFinish: () => setPending(null),
            onSuccess: () => {
                if (action === 'decline' && invitations.length === 1) {
                    onOpenChange(false);
                }
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                data-test="pending-invitations-modal"
                className="max-h-[calc(100dvh-2rem)] overflow-y-auto"
            >
                <DialogHeader>
                    <DialogTitle>Pending team invitations</DialogTitle>
                    <DialogDescription>
                        Accept or decline the teams you have been invited to
                        join.
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4">
                    {invitations.map((invitation) => (
                        <div
                            key={invitation.code}
                            data-test="pending-invitation-row"
                            className="rounded-lg border p-4"
                        >
                            <div className="space-y-1">
                                <p className="font-medium">
                                    {invitation.team.name}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {invitation.inviterName} invited you to join
                                    this team.
                                </p>
                            </div>

                            <div className="mt-4 flex flex-wrap justify-end gap-2">
                                {(['decline', 'accept'] as const).map(
                                    (action) => {
                                        const {
                                            label,
                                            pending: pendingLabel,
                                            variant,
                                        } = responses[action];
                                        const active =
                                            pending?.invitation.code ===
                                                invitation.code &&
                                            pending.action === action;

                                        return (
                                            <Button
                                                key={action}
                                                variant={variant}
                                                data-test={`pending-invitation-${action}`}
                                                className="min-w-30 data-[pending=true]:opacity-100"
                                                data-pending={active}
                                                disabled={pending !== null}
                                                aria-label={`${label} invitation to ${invitation.team.name}`}
                                                onClick={() =>
                                                    respond(invitation, action)
                                                }
                                            >
                                                {active ? pendingLabel : label}
                                                {active && (
                                                    <Spinner
                                                        aria-hidden="true"
                                                        className="motion-reduce:animate-none"
                                                    />
                                                )}
                                            </Button>
                                        );
                                    },
                                )}
                            </div>
                        </div>
                    ))}
                </div>
                <span role="status" className="sr-only">
                    {pending &&
                        `${responses[pending.action].pending} invitation to ${pending.invitation.team.name}`}
                </span>
            </DialogContent>
        </Dialog>
    );
}
