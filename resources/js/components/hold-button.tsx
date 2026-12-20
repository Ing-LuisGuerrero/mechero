import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export default function HoldButton({
    children,
    className,
    disabled,
    duration = 800,
    variant = 'default',
    onConfirm,
}: {
    children: ReactNode;
    className: string;
    disabled?: boolean;
    duration?: number;
    variant?: 'default' | 'outline';
    onConfirm: () => void;
}) {
    const fill = useRef<HTMLSpanElement>(null);
    const hold = useRef<Animation | null>(null);
    const label = useId();
    const hint = useId();
    const [armed, setArmed] = useState(false);
    function cancel() {
        hold.current?.cancel();
        hold.current = null;
        setArmed(false);
    }
    useEffect(() => {
        window.addEventListener('blur', cancel);
        document.addEventListener('visibilitychange', cancel);
        return () => {
            cancel();
            window.removeEventListener('blur', cancel);
            document.removeEventListener('visibilitychange', cancel);
        };
    }, []);

    return (
        <Button
            type="button"
            variant={variant}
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
                hold.current = animation;
                animation.onfinish = () => {
                    if (hold.current !== animation) return;
                    cancel();
                    if (
                        button.isConnected &&
                        !button.matches(':disabled') &&
                        !document.hidden
                    )
                        onConfirm();
                };
            }}
            onPointerMove={(event) => {
                if (!hold.current) return;
                const { left, right, top, bottom } =
                    event.currentTarget.getBoundingClientRect();
                if (
                    event.clientX < left ||
                    event.clientX > right ||
                    event.clientY < top ||
                    event.clientY > bottom
                )
                    cancel();
            }}
            onPointerUp={cancel}
            onLostPointerCapture={cancel}
            onPointerCancel={cancel}
            onBlur={cancel}
            onKeyDown={(event) => {
                if (event.key === 'Escape') cancel();
                if (
                    event.repeat &&
                    (event.key === 'Enter' || event.key === ' ')
                )
                    event.preventDefault();
            }}
            onClick={(event) => {
                // Keyboard and assistive activation confirm in place.
                if (event.detail !== 0 || hold.current) return;
                setArmed(!armed);
                if (armed) onConfirm();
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
                {armed ? 'Press again to confirm' : 'Hold to confirm'}
            </span>
        </Button>
    );
}
