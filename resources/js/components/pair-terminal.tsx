import { usePage } from '@inertiajs/react';
import { QrCode } from 'lucide-react';
import { useState, type SubmitEvent } from 'react';
import ConfirmAccount from '@/components/confirm-account';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { confirm, pair } from '@/routes/terminals';

type Review = {
    name: string;
    restaurant: string;
    branch: string;
    code: string;
    revision: string;
    requires_mfa: boolean;
};

export default function PairTerminal({ branch }: { branch: number }) {
    const { dashboard, currentTeam } = usePage().props;
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [review, setReview] = useState<Review>();
    const [recovery, setRecovery] = useState(false);
    const [error, setError] = useState('');
    const [sent, setSent] = useState(false);
    const scanned =
        typeof window === 'undefined'
            ? ''
            : location.hash.match(/^#pair=([A-F0-9]{12})$/)?.[1];

    function change(next: boolean) {
        if (busy) return;
        setReview(undefined);
        setError('');
        setRecovery(false);
        setSent(false);
        setOpen(next);
    }

    async function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        setBusy(true);
        setError('');
        try {
            const token = document.cookie.match(
                /(?:^|; )XSRF-TOKEN=([^;]+)/,
            )?.[1];
            const response = await fetch(
                (review ? confirm : pair).url([currentTeam!.slug, branch]),
                {
                    method: 'POST',
                    redirect: 'error',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
                        'X-Dashboard-Context': dashboard!.binding,
                    },
                    body: JSON.stringify(
                        review
                            ? {
                                  code: review.code,
                                  name: review.name,
                                  revision: review.revision,
                                  identifier: data.get('identifier'),
                                  confirmed: true,
                                  password: data.get('password'),
                                  factor: data.get('code'),
                                  recovery_code: data.get('recovery_code'),
                              }
                            : {
                                  code: data.get('request'),
                                  name: data.get('name'),
                              },
                    ),
                },
            );
            if (!response.ok) {
                if (review) form.reset();
                if (response.status === 422)
                    setError('Check the details and try again.');
                else if (response.status === 429)
                    setError('Too many attempts. Try again later.');
                else {
                    setReview(undefined);
                    setError(
                        'Check the code, terminal ID and branch access. Start again if the request expired.',
                    );
                }
                return;
            }
            if (review) setSent(true);
            else setReview(await response.json());
        } catch {
            if (review) form.reset();
            setError(
                'Could not confirm the result. Check the terminal before trying again.',
            );
        } finally {
            setBusy(false);
        }
    }

    return (
        <Dialog open={open} onOpenChange={change}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <QrCode />
                    Pair a terminal
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90svh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {sent
                            ? 'Finish on the terminal'
                            : review
                              ? 'Confirm this terminal'
                              : 'Pair a terminal'}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {sent
                            ? 'Select Check approval on the original screen and confirm the details before the request expires.'
                            : review
                              ? `${review.name} · ${review.restaurant} / ${review.branch} · 30 days`
                              : 'Use the request code shown on the shared screen. It expires after five minutes.'}
                    </DialogDescription>
                </DialogHeader>
                {sent ? (
                    <Button onClick={() => change(false)}>Done</Button>
                ) : (
                    <form
                        key={review?.revision ?? 'request'}
                        className="grid gap-4"
                        onSubmit={submit}
                    >
                        {review ? (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="identifier">
                                        Terminal ID on the shared screen
                                    </Label>
                                    <Input
                                        id="identifier"
                                        name="identifier"
                                        required
                                        inputMode="numeric"
                                        pattern="[0-9]{6}"
                                        maxLength={6}
                                        autoComplete="off"
                                        readOnly={busy}
                                    />
                                </div>
                                <ConfirmAccount
                                    requiresMfa={review.requires_mfa}
                                    processing={busy}
                                    recovery={recovery}
                                    setRecovery={setRecovery}
                                />
                            </>
                        ) : (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="request">
                                        Request code
                                    </Label>
                                    <Input
                                        id="request"
                                        name="request"
                                        required
                                        defaultValue={scanned}
                                        autoComplete="off"
                                        pattern="[a-fA-F0-9]{12}"
                                        maxLength={12}
                                        readOnly={busy}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Terminal name</Label>
                                    <Input
                                        id="name"
                                        name="name"
                                        placeholder="Front counter"
                                        required
                                        maxLength={80}
                                        readOnly={busy}
                                    />
                                </div>
                            </>
                        )}
                        {error && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {error}
                            </p>
                        )}
                        <PendingActionButton
                            type="submit"
                            processing={busy}
                            pendingLabel={review ? 'Confirming…' : 'Checking…'}
                            status="Checking pairing request."
                        >
                            {review ? 'Confirm pairing' : 'Review pairing'}
                        </PendingActionButton>
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={busy}
                            onClick={() => change(false)}
                        >
                            Cancel
                        </Button>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}
