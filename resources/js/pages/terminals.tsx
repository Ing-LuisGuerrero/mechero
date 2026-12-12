import { Head, usePage } from '@inertiajs/react';
import { Monitor } from 'lucide-react';
import { useState } from 'react';
import PairTerminal from '@/components/pair-terminal';
import { Badge } from '@/components/ui/badge';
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
import { index, review, revoke } from '@/routes/terminals';

type Device = {
    id: number;
    name: string;
    status: 'authorized' | 'expired' | 'revoked';
    authorized_at: string;
    expires_at: string;
};

function date(value: string) {
    return (
        <time dateTime={value}>
            {new Date(value).toLocaleString(undefined, {
                dateStyle: 'medium',
                timeStyle: 'short',
            })}
        </time>
    );
}

export default function Terminals() {
    const { dashboard, currentTeam } = usePage().props;
    const branches = dashboard!.terminalBranches;
    const [branch, setBranch] = useState<(typeof branches)[number]>();
    const [devices, setDevices] = useState<Device[]>([]);
    const [target, setTarget] = useState<
        Device & {
            revision: string;
            restaurant: string;
            branch: { name: string };
        }
    >();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const slug = currentTeam!.slug;

    async function request(url: string, revision?: string) {
        setBusy(true);
        setError('');
        setMessage('');
        try {
            const token = document.cookie.match(
                /(?:^|; )XSRF-TOKEN=([^;]+)/,
            )?.[1];
            const response = await fetch(url, {
                method: revision ? 'DELETE' : 'GET',
                redirect: 'error',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
                    'X-Dashboard-Context': dashboard!.binding,
                },
                body: revision
                    ? JSON.stringify({ confirmed: true, revision })
                    : undefined,
            });
            if ([401, 403, 419].includes(response.status)) {
                window.location.reload();
                return;
            }
            if (response.status >= 500) throw new Error();
            if (!response.ok) {
                setError(
                    response.status === 404
                        ? 'No terminal found in this branch.'
                        : 'The terminal changed. Check its status again.',
                );
                return;
            }
            return await response.json();
        } catch {
            setError(
                'Could not confirm the current status. Select the branch again to refresh.',
            );
        } finally {
            setTarget(undefined);
            setBusy(false);
        }
    }

    async function select(next: (typeof branches)[number]) {
        setBranch(next);
        setDevices([]);
        setMessage('');
        setError('');
        if (next.view) {
            const result = await request(index.url([slug, next.id]));
            if (result) setDevices(result.terminals);
        }
    }

    async function check(id: number, revision?: string) {
        const url = (revision ? revoke : review).url([slug, branch!.id, id]);
        const result = await request(url, revision);
        if (!result) return;
        if (result.revision) {
            setTarget(result);
        } else {
            setDevices((items) =>
                items.map((item) => (item.id === id ? result : item)),
            );
            setMessage(`${result.name} #${id} is ${result.status}.`);
        }
    }

    return (
        <main className="w-full max-w-4xl space-y-6 p-6 md:p-10">
            <Head title="Terminals" />
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam!.name}
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">
                    Terminals
                </h1>
                <p className="text-sm text-muted-foreground">
                    Choose a branch to check shared devices. Authorization lasts
                    30 days.
                </p>
            </header>
            <div className="flex flex-wrap gap-2">
                {branches.map((item) => (
                    <Button
                        key={item.id}
                        disabled={busy}
                        className="h-auto min-h-9 max-w-full wrap-anywhere whitespace-normal"
                        variant={branch?.id === item.id ? 'default' : 'outline'}
                        aria-pressed={branch?.id === item.id}
                        onClick={() => select(item)}
                    >
                        {item.name}
                    </Button>
                ))}
            </div>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {message && (
                <p role="status" className="text-sm">
                    {message}
                </p>
            )}
            {busy && !target && <p role="status">Checking terminal access…</p>}
            {branch?.view && !busy && !error && !devices.length && (
                <p>No terminals in this branch.</p>
            )}
            {branch?.authorize && !busy && (
                <PairTerminal key={branch.id} branch={branch.id} />
            )}
            {branch?.revoke && !branch.view && (
                <form
                    key={branch.id}
                    className="flex flex-wrap gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void check(
                            Number(new FormData(event.currentTarget).get('id')),
                        );
                    }}
                >
                    <Input
                        required
                        name="id"
                        type="number"
                        min="1"
                        placeholder="Terminal ID"
                        aria-label="Terminal ID"
                        className="w-44"
                    />
                    <Button disabled={busy}>Review terminal</Button>
                </form>
            )}
            {devices.map((device) => (
                <article
                    key={device.id}
                    className="flex flex-wrap items-center gap-4 rounded-xl border bg-card p-5"
                >
                    <Monitor className="size-5 text-muted-foreground" />
                    <div className="min-w-0 flex-1 basis-52 space-y-2 wrap-anywhere">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="font-medium">
                                {device.name} #{device.id}
                            </h2>
                            <Badge
                                variant={
                                    device.status === 'authorized'
                                        ? 'default'
                                        : 'secondary'
                                }
                                className="capitalize"
                            >
                                {device.status}
                            </Badge>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Authorized {date(device.authorized_at)}
                            <br />
                            {device.status === 'expired'
                                ? 'Expired'
                                : 'Original expiry'}{' '}
                            {date(device.expires_at)}
                        </p>
                    </div>
                    {branch?.revoke && device.status === 'authorized' && (
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => check(device.id)}
                        >
                            Revoke access
                        </Button>
                    )}
                </article>
            ))}
            <Dialog
                open={!!target}
                onOpenChange={(open) => {
                    if (!open && !busy) setTarget(undefined);
                }}
            >
                {target && (
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle className="wrap-anywhere">
                                Revoke access for {target.name} #{target.id}?
                            </DialogTitle>
                            <DialogDescription className="wrap-anywhere">
                                This device will lose access to{' '}
                                {target.restaurant} at {target.branch.name}{' '}
                                immediately. Anyone using it will be signed out.
                                Other terminals will stay authorized.
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => setTarget(undefined)}
                            >
                                Cancel
                            </Button>
                            <Button
                                variant="destructive"
                                disabled={busy}
                                onClick={() =>
                                    check(target.id, target.revision)
                                }
                            >
                                Confirm revocation
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                )}
            </Dialog>
        </main>
    );
}
