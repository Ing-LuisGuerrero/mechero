import { useEffect, useRef, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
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
    function cancel() {
        hold.current?.cancel();
        hold.current = null;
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
        <Dialog>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant={variant}
                    className={cn(
                        className,
                        'relative isolate h-auto min-h-12 touch-manipulation flex-col gap-0 overflow-hidden py-1 whitespace-normal select-none [-webkit-touch-callout:none]',
                    )}
                    disabled={disabled}
                    aria-description="Hold until the bar fills, or activate with the keyboard to confirm."
                    onContextMenu={(event) => event.preventDefault()}
                    onPointerDown={(event) => {
                        const button = event.currentTarget;
                        if (
                            !event.isPrimary ||
                            event.button !== 0 ||
                            button.matches(':disabled')
                        )
                            return;
                        button.setPointerCapture(event.pointerId);
                        const animation = fill.current!.animate(
                            [
                                { transform: 'scaleX(0)' },
                                { transform: 'scaleX(1)' },
                            ],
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
                    }}
                    onClick={(event) => {
                        // Keyboard and assistive activation have no pointer hold.
                        if (event.detail !== 0) event.preventDefault();
                    }}
                >
                    <span
                        ref={fill}
                        aria-hidden
                        className={cn(
                            'pointer-events-none absolute inset-0 -z-10 origin-left [transform:scaleX(0)]',
                            variant === 'outline'
                                ? 'bg-red-500/20'
                                : 'bg-black/25',
                        )}
                    />
                    <span className="flex items-center gap-2">{children}</span>
                    <span aria-hidden className="text-xs font-medium">
                        Hold for {duration / 1000} s
                    </span>
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle className="flex items-center gap-2 pr-6">
                    {children}
                </DialogTitle>
                <DialogDescription>
                    Confirm this action or cancel to return to the ticket.
                </DialogDescription>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline">Cancel</Button>
                    </DialogClose>
                    <DialogClose asChild>
                        <Button disabled={disabled} onClick={onConfirm}>
                            Confirm
                        </Button>
                    </DialogClose>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
