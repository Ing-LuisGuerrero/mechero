import {
    useContext,
    useId,
    useLayoutEffect,
    useRef,
    useState,
    type PointerEvent,
    type ReactNode,
} from 'react';
import { Gesture } from '@/components/guarded-actions';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

function inside(event: PointerEvent<HTMLButtonElement>) {
    const { left, right, top, bottom } =
        event.currentTarget.getBoundingClientRect();
    return (
        event.clientX >= left &&
        event.clientX < right &&
        event.clientY >= top &&
        event.clientY < bottom
    );
}

export default function HoldButton({
    children,
    className,
    'data-service-focus': focusKey,
    disabled,
    duration = 800,
    variant = 'default',
    onConfirm,
}: {
    children: ReactNode;
    className: string;
    'data-service-focus'?: string;
    disabled?: boolean;
    duration?: number;
    variant?: 'default' | 'outline';
    onConfirm: () => void;
}) {
    const gesture = useContext(Gesture);
    const fill = useRef<HTMLSpanElement>(null);
    const hold = useRef<{ pointerId: number; animation: Animation } | null>(
        null,
    );
    const label = useId();
    const hint = useId();
    const [armed, setArmed] = useState<'pointer' | 'keyboard' | null>(null);
    function cancel() {
        hold.current?.animation.cancel();
        hold.current = null;
        setArmed(null);
    }
    useLayoutEffect(() => {
        window.addEventListener('blur', cancel);
        document.addEventListener('visibilitychange', cancel);
        return () => {
            cancel();
            window.removeEventListener('blur', cancel);
            document.removeEventListener('visibilitychange', cancel);
        };
    }, [disabled, gesture]);

    return (
        <Button
            type="button"
            variant={variant}
            data-service-focus={focusKey}
            className={cn(
                className,
                'relative isolate h-auto min-h-12 touch-manipulation flex-col gap-0 overflow-hidden py-1 whitespace-normal select-none [-webkit-touch-callout:none]',
            )}
            disabled={disabled}
            aria-labelledby={label}
            aria-describedby={hint}
            onContextMenu={(event) => event.preventDefault()}
            onPointerDown={(event) => {
                const button = event.currentTarget;
                if (
                    !event.isPrimary ||
                    event.button !== 0 ||
                    button.matches(':disabled')
                )
                    return;
                cancel();
                button.setPointerCapture(event.pointerId);
                const animation = fill.current!.animate(
                    [{ transform: 'scaleX(0)' }, { transform: 'scaleX(1)' }],
                    { duration, fill: 'forwards' },
                );
                hold.current = { pointerId: event.pointerId, animation };
                animation.onfinish = () => {
                    if (hold.current?.animation === animation)
                        setArmed('pointer');
                };
            }}
            onPointerMove={(event) => {
                if (
                    hold.current?.pointerId === event.pointerId &&
                    !inside(event)
                )
                    cancel();
            }}
            onPointerUp={(event) => {
                if (hold.current?.pointerId !== event.pointerId) return;
                const ready = hold.current.animation.playState === 'finished';
                cancel();
                if (
                    ready &&
                    inside(event) &&
                    !document.hidden &&
                    !event.currentTarget.matches(':disabled')
                )
                    onConfirm();
            }}
            onLostPointerCapture={cancel}
            onPointerCancel={cancel}
            onBlur={cancel}
            onKeyDown={(event) => {
                if (event.key === 'Escape') cancel();
            }}
            onClick={(event) => {
                // Pointer release already handled the gesture. Only keyboard and
                // assistive clicks can start a separate in-place confirmation.
                if (event.detail !== 0 || hold.current) {
                    event.preventDefault();
                    event.stopPropagation();
                    return;
                }
                if (armed === 'keyboard') {
                    cancel();
                    onConfirm();
                } else setArmed('keyboard');
            }}
        >
            <span
                ref={fill}
                aria-hidden
                className={cn(
                    'pointer-events-none absolute inset-0 -z-10 origin-left [transform:scaleX(0)]',
                    variant === 'outline' ? 'bg-red-500/20' : 'bg-black/25',
                )}
            />
            <span id={label} className="flex items-center gap-2">
                {children}
            </span>
            <span id={hint} aria-live="polite" className="text-xs font-medium">
                {armed === 'pointer'
                    ? 'Release to confirm'
                    : armed === 'keyboard'
                      ? 'Press again to confirm'
                      : 'Hold to confirm'}
            </span>
        </Button>
    );
}
