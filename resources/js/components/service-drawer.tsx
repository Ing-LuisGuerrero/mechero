import { ChevronDown } from 'lucide-react';
import {
    useRef,
    useState,
    type PointerEvent,
    type ReactNode,
    type Ref,
} from 'react';
import { Dialog, DialogContent } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type HandleProps = {
    label: 'product' | 'table';
    compact: boolean;
    disabled: boolean;
    toggle: () => void;
    dismiss: () => void;
    blocked?: string;
};

function DrawerHandle({
    label,
    compact,
    disabled,
    toggle,
    dismiss,
    blocked,
}: HandleProps) {
    const start = useRef<number | null>(null);
    const [cue, setCue] = useState('');
    function drag(e: PointerEvent<HTMLButtonElement>, release = false) {
        if (start.current === null || !e.isPrimary) return;
        const sheet = e.currentTarget.parentElement!;
        const delta = e.clientY - start.current;
        const close = compact && delta >= 92 && !blocked;
        const snap = compact ? delta <= -56 : delta >= 56;
        if (
            release ||
            e.type === 'pointercancel' ||
            e.type === 'lostpointercapture'
        ) {
            start.current = null;
            setCue('');
            if (release && close) return dismiss();
            sheet.style.removeProperty('--pull');
            sheet.style.removeProperty('transition');
            if (release && (snap || (!cue && Math.abs(delta) < 5))) toggle();
            return;
        }
        if (Math.abs(delta) < 5 && !cue) return;
        const distance = compact
            ? Math.min(delta, blocked ? 16 : 160)
            : Math.max(-10, delta);
        sheet.style.transition = 'none';
        sheet.style.setProperty('--pull', `${distance}px`);
        const action = !compact ? 'collapse' : delta < 0 ? 'expand' : 'close';
        setCue(
            blocked && action === 'close'
                ? blocked
                : `${close || snap ? 'Release' : 'Pull'} to ${action}`,
        );
    }
    return (
        <button
            className="relative flex h-12 w-full shrink-0 touch-none items-center justify-center select-none lg:hidden"
            aria-label={`${compact ? 'Expand' : 'Collapse'} ${label}`}
            aria-expanded={!compact}
            disabled={disabled}
            onPointerDown={(e) => {
                if (disabled || !e.isPrimary || e.button !== 0) return;
                e.currentTarget.setPointerCapture(e.pointerId);
                start.current = e.clientY;
            }}
            onPointerMove={(e) => drag(e)}
            onPointerUp={(e) => drag(e, true)}
            onPointerCancel={drag}
            onLostPointerCapture={drag}
            onClick={(e) => {
                if (!e.detail) toggle();
            }}
        >
            {!compact && !cue && (
                <span className="absolute left-4 flex items-center gap-1 text-sm font-semibold text-orange-700 dark:text-orange-300">
                    Collapse <ChevronDown className="size-4" />
                </span>
            )}
            {cue ? (
                <span className="text-sm font-semibold text-orange-700 dark:text-orange-300">
                    {cue}
                </span>
            ) : (
                <span className="h-1.5 w-11 rounded-full bg-zinc-300 dark:bg-zinc-600" />
            )}
        </button>
    );
}

export default function ServiceDrawer({
    ref,
    children,
    closeDisabled,
    ...handle
}: HandleProps & {
    ref?: Ref<HTMLDivElement>;
    children: ReactNode;
    closeDisabled: boolean;
}) {
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !closeDisabled) handle.dismiss();
            }}
        >
            <DialogContent
                onOpenAutoFocus={(e) => {
                    e.preventDefault();
                    (e.currentTarget as HTMLElement).focus();
                }}
                ref={ref}
                closeDisabled={closeDisabled}
                data-compact={handle.compact}
                style={
                    handle.label === 'table'
                        ? ({
                              '--compact': 'calc(438px + var(--feedback, 0px))',
                          } as React.CSSProperties)
                        : undefined
                }
                overlayClassName="bg-black/45 max-lg:backdrop-blur-sm"
                className={cn(
                    'dish-sheet flex max-w-full flex-col gap-0 overflow-hidden rounded-t-[26px] rounded-b-none border-none bg-white p-0 wrap-anywhere sm:max-w-full lg:max-h-[92dvh] lg:rounded-3xl dark:bg-zinc-900 [&>button:last-child]:top-1 [&>button:last-child]:right-2 [&>button:last-child]:grid [&>button:last-child]:size-11 [&>button:last-child]:place-items-center',
                    handle.label === 'table'
                        ? 'has-[[role=alert]]:[--feedback:4rem] lg:max-w-md lg:pt-5'
                        : 'lg:max-w-[min(95vw,780px)]',
                )}
            >
                <DrawerHandle {...handle} />
                {children}
            </DialogContent>
        </Dialog>
    );
}
