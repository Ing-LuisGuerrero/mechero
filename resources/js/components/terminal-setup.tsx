import { useEffect, useState } from 'react';
import PendingActionButton from '@/components/pending-action-button';
import { terminalRequest } from '@/lib/browser-mode';

type Pairing = {
    code: string;
    identifier: string;
    qr?: string;
    expires: string;
    review: {
        name: string;
        branch: string;
        restaurant: string;
        revision: string;
    } | null;
};

export default function TerminalSetup() {
    const [pairing, setPairing] = useState<Pairing | null>(null);
    const [busy, setBusy] = useState('load');
    const [message, setMessage] = useState('');
    useEffect(() => {
        let current = true;
        terminalRequest('pairing')
            .then(async (response) => {
                if (!response.ok) throw new Error();
                const result = await response.json();
                if (current) setPairing(result.pairing);
            })
            .catch(() => {
                if (current) setMessage('Could not check pairing. Try again.');
            })
            .finally(() => {
                if (current) setBusy('');
            });
        return () => {
            current = false;
        };
    }, []);

    async function update(action: 'start' | 'cancel' | 'check') {
        setBusy(action);
        setMessage('');
        try {
            const response = await terminalRequest(
                action === 'cancel' ? 'pairing/cancel' : 'pairing',
                action === 'check' ? undefined : { code: pairing?.code },
            );
            if (!response.ok) throw new Error();
            const result = await response.json();
            setPairing(result.pairing);
            if (action === 'check' && !result.pairing?.review)
                setMessage(
                    result.pairing
                        ? 'Waiting for administrator approval.'
                        : 'Request expired or cancelled. Start again.',
                );
        } catch {
            setMessage(
                'Could not check pairing. Reload to check the latest status.',
            );
        } finally {
            setBusy('');
        }
    }
    if (busy === 'load') return <p role="status">Checking terminal…</p>;
    return (
        <div className="grid gap-3 text-sm">
            {pairing ? (
                <>
                    {pairing.review ? (
                        <div className="space-y-1 rounded-lg border p-4 wrap-anywhere">
                            <p className="font-semibold">
                                {pairing.review.name}
                            </p>
                            <p>
                                {pairing.review.restaurant} ·{' '}
                                {pairing.review.branch}
                            </p>
                            <p>Authorization lasts 30 days.</p>
                        </div>
                    ) : (
                        <>
                            <p>
                                Scan with your personal device or enter the
                                request code in Dashboard → Terminals → Pair a
                                terminal.
                            </p>
                            <img
                                src={pairing.qr}
                                alt="Pairing request QR code"
                                className="mx-auto size-40 rounded-lg"
                            />
                            <dl className="grid grid-cols-[auto_1fr] gap-2 rounded-lg bg-muted p-4">
                                <dt>Request code</dt>
                                <dd className="text-right font-mono font-semibold tracking-wider">
                                    {pairing.code}
                                </dd>
                                <dt>Terminal ID</dt>
                                <dd className="text-right font-mono font-semibold tracking-wider">
                                    {pairing.identifier}
                                </dd>
                            </dl>
                            <p className="text-center text-muted-foreground">
                                Expires at{' '}
                                {new Date(pairing.expires).toLocaleTimeString()}
                            </p>
                            <PendingActionButton
                                processing={busy === 'check'}
                                disabled={!!busy}
                                onClick={() => update('check')}
                                status="Checking approval."
                                pendingLabel="Checking…"
                            >
                                Check approval
                            </PendingActionButton>
                        </>
                    )}
                    <PendingActionButton
                        variant="ghost"
                        processing={busy === 'cancel'}
                        disabled={!!busy}
                        onClick={() => update('cancel')}
                        status="Cancelling pairing."
                        pendingLabel="Cancelling…"
                    >
                        Cancel pairing
                    </PendingActionButton>
                </>
            ) : (
                <PendingActionButton
                    processing={busy === 'start'}
                    onClick={() => update('start')}
                    status="Starting pairing."
                    pendingLabel="Starting…"
                >
                    Start pairing
                </PendingActionButton>
            )}
            {message && <p role="status">{message}</p>}
        </div>
    );
}
