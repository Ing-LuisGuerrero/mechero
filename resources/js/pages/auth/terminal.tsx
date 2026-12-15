import { Head } from '@inertiajs/react';
import { Monitor, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import PendingActionButton from '@/components/pending-action-button';
import TerminalSetup from '@/components/terminal-setup';
import { Button } from '@/components/ui/button';
import { switchBrowserMode, useServiceLoginLock } from '@/lib/browser-mode';

export default function Terminal({ active }: { active: boolean }) {
    const lock = useServiceLoginLock();
    const [pending, setPending] = useState(false);
    const [failed, setFailed] = useState(false);
    const [connected, setConnected] = useState(false);

    async function changeMode() {
        setPending(true);
        setFailed(false);
        try {
            await lock.run(() => switchBrowserMode(!active));
        } catch {
            setFailed(true);
            setPending(false);
        }
    }

    return (
        <>
            <Head title="Shared terminal" />
            {active && <TerminalSetup onConnection={setConnected} />}
            {!connected && (
                <>
                    <div className="flex items-start gap-3 rounded-lg border bg-muted/50 p-4 text-sm">
                        {active ? (
                            <ShieldCheck className="size-5 shrink-0" />
                        ) : (
                            <Monitor className="size-5 shrink-0" />
                        )}
                        <div className="space-y-2">
                            <p className="font-semibold">
                                {active
                                    ? 'This browser is in terminal mode'
                                    : 'This signs you out of every tab'}
                            </p>
                            <p>
                                {active
                                    ? 'No restaurant is connected. Personal sign-in is unavailable until you leave terminal mode.'
                                    : 'Your account, Dashboard and personal Service sessions will end in this browser. Unfinished sign-ins and unsaved work will be lost. Other devices won’t change.'}
                            </p>
                        </div>
                    </div>
                    {failed && (
                        <p role="alert" className="text-sm text-destructive">
                            Could not confirm this change. Reload the page to
                            check the current mode.
                        </p>
                    )}
                    <div className="grid gap-2">
                        <PendingActionButton
                            type="button"
                            variant={active ? 'outline' : 'default'}
                            processing={pending}
                            onClick={changeMode}
                            pendingLabel="Switching…"
                            status="Changing browser mode."
                        >
                            {active
                                ? 'Leave terminal mode'
                                : 'Switch to terminal mode'}
                        </PendingActionButton>
                        {!active && (
                            <Button asChild variant="ghost">
                                <a
                                    href="/service-login"
                                    aria-disabled={pending}
                                    onClick={(event) => {
                                        if (pending) event.preventDefault();
                                    }}
                                >
                                    Cancel
                                </a>
                            </Button>
                        )}
                    </div>
                </>
            )}
        </>
    );
}

Terminal.layout = {
    title: 'Shared terminal',
    description:
        'Use this browser for one restaurant branch. An administrator pairs it from a separate device.',
};
