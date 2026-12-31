import { ArrowRight, Check, Clock3, Minimize2, Search } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { Seating } from '@/components/service-floor';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useInitials } from '@/hooks/use-initials';

type Approver = {
    name: string;
    selection: string;
    employeeNumber?: number;
};

export type GuestApproval = Extract<Seating, { visit: number }> & {
    id: string;
    requester: string;
    branch: string;
    tableName: string;
    remaining: number;
    requestStarted?: number;
    candidates: Approver[];
    unavailable?: 'authority' | 'pin' | 'paused';
    retryAfter?: number | null;
};

export type ApprovalInput = { approval: string } & (
    | { action: 'retry' | 'dismiss' }
    | { action: 'confirm'; selection: string; service_pin: string }
);

export type ApprovalState = { approval?: GuestApproval | null };
export type SeatingResult = ApprovalState &
    (
        | { opened: boolean; result?: never }
        | { result: 'approval_required'; approval: GuestApproval }
        | { result: 'updated' | 'pending' | 'stale' | 'denied' | 'dismissed' }
    );

export type SaveSeating = (
    input: Seating | ApprovalInput,
    signal: AbortSignal,
) => Promise<SeatingResult>;

export default function ServiceApproval({
    review,
    active,
    open,
    canEdit,
    setOpen,
    saveSeating,
    finish,
}: {
    review: GuestApproval;
    active: boolean;
    open: boolean;
    canEdit: boolean;
    setOpen: (show: boolean) => void;
    saveSeating: SaveSeating;
    finish: (edit: boolean) => void;
}) {
    const initials = useInitials();
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState<string>();
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const deadline = useRef(Infinity);
    const [seconds, setSeconds] = useState(Math.ceil(review.remaining / 1000));
    useLayoutEffect(() => {
        if (!active) return;
        // Count transit time, including the initial page load. Polls can only shorten the deadline.
        deadline.current = Math.min(
            deadline.current,
            (review.requestStarted ?? performance.timeOrigin) +
                review.remaining,
        );
        let timer: number;
        function tick() {
            const remaining = Math.max(0, deadline.current - Date.now());
            const left = Math.ceil(remaining / 1000);
            setSeconds(left);
            if (left)
                timer = window.setTimeout(tick, remaining - (left - 1) * 1000);
        }
        tick();
        return () => window.clearTimeout(timer);
    }, [active, review.remaining, review.requestStarted]);
    const expired = !active || seconds === 0;
    const time = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    const { candidates, unavailable } = review;
    const retryIn = Math.max(
        0,
        (review.retryAfter ?? 0) - Math.ceil(review.remaining / 1000) + seconds,
    );
    const approver =
        candidates.length === 1
            ? candidates[0]
            : candidates.find((person) => person.selection === selected);
    if (selected !== approver?.selection) {
        setSelected(approver?.selection);
        setSearch('');
        setError('');
    }
    const query = search.trim().toLocaleLowerCase();
    const matches = candidates.filter(({ name }) =>
        name.toLocaleLowerCase().includes(query),
    );

    async function submit(input: ApprovalInput, back = false) {
        if (busy) return;
        if (!active) return finish(back);
        if (input.action !== 'dismiss' && Date.now() >= deadline.current)
            return;
        setBusy(true);
        setError('');
        try {
            const { result, approval } = await saveSeating(
                input,
                AbortSignal.timeout(10000),
            );
            if (
                result === 'updated' ||
                result === 'dismissed' ||
                (result === 'stale' && input.action === 'dismiss')
            ) {
                finish(back);
            } else if (
                result === 'denied' &&
                approval?.candidates.some(
                    (person) => person.selection === approver?.selection,
                )
            ) {
                setError(
                    'Could not verify this approval. Check the selected employee and try again.',
                );
            }
        } catch (failure) {
            setError(
                failure instanceof Response && failure.status === 429
                    ? 'Service is busy. No PIN attempt was counted. Try again shortly.'
                    : 'Could not confirm the result. Check the latest table before trying again.',
            );
        } finally {
            setBusy(false);
        }
    }
    function dismiss(back: boolean) {
        void submit({ approval: review.id, action: 'dismiss' }, back);
    }

    return (
        <>
            <Button
                variant="outline"
                className="col-span-full flex h-11 rounded-full border-orange-200 bg-orange-50 text-orange-900 tabular-nums hover:bg-orange-100 md:col-span-1 dark:border-orange-800 dark:bg-orange-950 dark:text-orange-200"
                onClick={() => setOpen(true)}
            >
                <Clock3 /> {expired ? 'Review expired' : `Approval · ${time}`}
            </Button>
            <Dialog
                open={open}
                onOpenChange={(show) => {
                    if (!show && !busy) dismiss(false);
                }}
            >
                <DialogContent
                    closeDisabled={busy}
                    overlayClassName="bg-black/45 backdrop-blur-sm"
                    className="max-h-[94dvh] gap-4 overflow-y-auto rounded-3xl bg-white p-5 text-zinc-900 sm:max-w-md dark:bg-zinc-900 dark:text-zinc-100 [&>button:last-child]:top-2 [&>button:last-child]:right-2 [&>button:last-child]:grid [&>button:last-child]:size-11 [&>button:last-child]:place-items-center"
                >
                    <div className="pr-8">
                        <DialogTitle className="text-xl tracking-tight">
                            {expired ? 'Review expired' : 'Approve guest count'}
                        </DialogTitle>
                        <DialogDescription className="mt-1 wrap-anywhere">
                            Requested by {review.requester}
                        </DialogDescription>
                    </div>
                    <div className="grid gap-2 rounded-2xl bg-zinc-100 p-4 text-sm wrap-anywhere dark:bg-zinc-800">
                        <p>
                            {review.branch} · Table {review.tableName}
                        </p>
                        <p className="flex flex-wrap items-center gap-3 text-2xl font-semibold tracking-tight tabular-nums">
                            <span className="text-zinc-500 dark:text-zinc-400">
                                {review.previous}
                            </span>
                            <ArrowRight aria-label="to" className="size-5" />
                            <span>
                                {review.guests}{' '}
                                {review.guests === 1 ? 'guest' : 'guests'}
                            </span>
                        </p>
                    </div>
                    <form
                        autoComplete="off"
                        className="grid gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (busy || expired || !approver) return;
                            const input =
                                event.currentTarget.elements.namedItem(
                                    'service_pin',
                                ) as HTMLInputElement;
                            const pin = input.value;
                            input.value = '';
                            void submit({
                                approval: review.id,
                                action: 'confirm',
                                selection: approver.selection,
                                service_pin: pin,
                            });
                        }}
                    >
                        {expired ? (
                            <p role="status" className="text-sm">
                                This request is no longer active. Check the
                                latest table details before saving again.
                            </p>
                        ) : unavailable ? (
                            <p
                                role="status"
                                className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900"
                            >
                                {unavailable === 'authority'
                                    ? 'No one else can approve here. Ask the owner to grant approval rights in Dashboard.'
                                    : unavailable === 'pin'
                                      ? 'An authorized employee needs to set up a Service PIN before approving.'
                                      : retryIn > 0
                                        ? `PIN checks are paused. Retry in ${retryIn} seconds. If this request expires, review the change again.`
                                        : 'Retry to check which approvers are available.'}
                            </p>
                        ) : (
                            <>
                                <fieldset
                                    disabled={busy}
                                    className="grid min-w-0 gap-2"
                                >
                                    <legend className="mb-2 text-sm font-semibold">
                                        Approver
                                    </legend>
                                    {candidates.length > 1 && (
                                        <label className="relative">
                                            <Search className="absolute top-3.5 left-3 size-4 text-muted-foreground" />
                                            <Input
                                                type="search"
                                                aria-label="Search approvers"
                                                placeholder="Search by name"
                                                className="h-11 rounded-xl pl-9"
                                                value={search}
                                                onChange={(event) => {
                                                    setSearch(
                                                        event.target.value,
                                                    );
                                                    setSelected(undefined);
                                                    setError('');
                                                }}
                                            />
                                        </label>
                                    )}
                                    <div className="grid max-h-40 gap-1 overflow-y-auto overscroll-contain">
                                        {matches.map((person) => (
                                            <button
                                                type="button"
                                                key={person.selection}
                                                aria-pressed={
                                                    person === approver
                                                }
                                                onClick={() => {
                                                    setSelected(
                                                        person.selection,
                                                    );
                                                    setError('');
                                                }}
                                                className="flex min-h-12 items-center gap-3 rounded-xl border border-transparent px-3 py-1.5 text-left text-sm font-medium wrap-anywhere hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset aria-pressed:border-orange-300 aria-pressed:bg-orange-50 dark:aria-pressed:border-orange-800 dark:aria-pressed:bg-orange-950"
                                            >
                                                <span
                                                    aria-hidden
                                                    className="grid size-8 shrink-0 place-items-center rounded-full bg-orange-100 text-xs font-semibold text-orange-900"
                                                >
                                                    {initials(person.name)}
                                                </span>
                                                <span>
                                                    {person.name}
                                                    {person.employeeNumber && (
                                                        <span className="block text-xs font-normal text-muted-foreground">
                                                            Employee #
                                                            {
                                                                person.employeeNumber
                                                            }
                                                        </span>
                                                    )}
                                                </span>
                                                {person === approver && (
                                                    <Check className="ml-auto size-4 shrink-0" />
                                                )}
                                            </button>
                                        ))}
                                        {candidates.length > 1 &&
                                            !matches.length && (
                                                <p className="p-2 text-sm text-muted-foreground">
                                                    No matching approvers.
                                                </p>
                                            )}
                                    </div>
                                </fieldset>
                                {approver && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="approval-pin">
                                            Six-digit Service PIN
                                        </Label>
                                        <Input
                                            key={approver.selection}
                                            id="approval-pin"
                                            name="service_pin"
                                            type="password"
                                            autoComplete="off"
                                            inputMode="numeric"
                                            pattern="[0-9]{6}"
                                            maxLength={6}
                                            required
                                            readOnly={busy}
                                            className="h-12 rounded-xl text-center tracking-[0.5em] md:text-xl"
                                        />
                                    </div>
                                )}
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
                        <div className="grid gap-2">
                            <div className="flex gap-2 [&>button]:h-12 [&>button]:flex-1 [&>button]:rounded-full">
                                <Button
                                    type="button"
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => dismiss(canEdit)}
                                >
                                    {canEdit ? 'Back' : 'Dismiss'}
                                </Button>
                                {!expired &&
                                    (unavailable ? (
                                        <Button
                                            type="button"
                                            disabled={busy}
                                            onClick={() =>
                                                void submit({
                                                    approval: review.id,
                                                    action: 'retry',
                                                })
                                            }
                                        >
                                            Retry
                                        </Button>
                                    ) : (
                                        <Button
                                            type="submit"
                                            disabled={busy || !approver}
                                            className="bg-orange-700 text-white hover:bg-orange-800"
                                        >
                                            Approve
                                        </Button>
                                    ))}
                            </div>
                            {!expired && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    disabled={busy}
                                    onClick={() => setOpen(false)}
                                    className="h-11 rounded-full tabular-nums"
                                >
                                    <Minimize2 /> Minimize · {time}
                                </Button>
                            )}
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
