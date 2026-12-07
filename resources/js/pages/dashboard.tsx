import { Head, usePage } from '@inertiajs/react';
import { useLayoutEffect, useState } from 'react';
import PendingInvitationsModal from '@/components/pending-invitations-modal';
import { dashboard } from '@/routes';
import type { DashboardInvitation } from '@/types';

type Props = {
    pendingInvitations?: DashboardInvitation[];
};

export default function Dashboard({ pendingInvitations = [] }: Props) {
    const signedIn = usePage().flash?.signedIn === true;
    const [showInvitations, setShowInvitations] = useState(
        pendingInvitations.length > 0,
    );

    useLayoutEffect(() => {
        if (
            !signedIn ||
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            return;
        }

        const mark = document.querySelector<SVGSVGElement>(
            '[data-sidebar="sidebar"] [data-burner-mark]',
        );
        if (!mark?.getClientRects().length) {
            return;
        }

        mark.classList.add('burner-igniting');
        return () => mark.classList.remove('burner-igniting');
    }, [signedIn]);

    return (
        <>
            <Head title="Dashboard" />
            <PendingInvitationsModal
                invitations={pendingInvitations}
                open={pendingInvitations.length > 0 && showInvitations}
                onOpenChange={setShowInvitations}
            />
            <div className="flex flex-1 flex-col gap-4 p-4 md:p-6">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Dashboard
                </h1>
                <div
                    aria-hidden="true"
                    className="grid flex-1 gap-4 md:grid-cols-3 md:grid-rows-[auto_1fr]"
                >
                    {[0, 1, 2].map((panel) => (
                        <div
                            key={panel}
                            className="aspect-video rounded-xl border bg-card"
                        />
                    ))}
                    <div className="min-h-48 rounded-xl border bg-card md:col-span-3" />
                </div>
            </div>
        </>
    );
}

Dashboard.layout = (props: { currentTeam?: { slug: string } | null }) => ({
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: props.currentTeam ? dashboard(props.currentTeam.slug) : '/',
        },
    ],
});
