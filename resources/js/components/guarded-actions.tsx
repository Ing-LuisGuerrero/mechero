import { useEffect, useRef, useState, type ReactNode } from 'react';

// Start each replacement set of actions disabled, even when a floor update
// remounts the ticket. A repeated tap must not activate the new control.
export default function GuardedActions({
    children,
    guarded,
    busy = false,
    className,
}: {
    children: ReactNode;
    guarded: boolean;
    busy?: boolean;
    className: string;
}) {
    const [settling, setSettling] = useState(guarded);
    const pressed = useRef<HTMLButtonElement | null>(null);
    useEffect(() => {
        if (!settling) return;
        const timer = window.setTimeout(() => setSettling(false), 500);
        return () => window.clearTimeout(timer);
    }, [settling]);
    return (
        <fieldset
            className={className}
            disabled={busy || settling}
            onPointerDownCapture={(event) => {
                pressed.current = (event.target as Element).closest(
                    'button:enabled',
                );
            }}
            onPointerCancelCapture={() => {
                pressed.current = null;
            }}
            onClickCapture={(event) => {
                // Touch release can synthesize a click on a replacement after a floor refresh.
                const button = (event.target as Element).closest('button');
                const startedHere = pressed.current === button;
                pressed.current = null;
                if (event.detail && button && !startedHere) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            }}
        >
            {children}
        </fieldset>
    );
}
