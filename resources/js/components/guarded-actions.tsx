import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';

// Replace only the controls, never their editor. Busy interrupts a gesture
// without starting another delay for the same decision.
export default function GuardedActions({
    children,
    identity,
    guardOnMount = true,
    busy = false,
    className,
}: {
    children: ReactNode;
    identity: string;
    guardOnMount?: boolean;
    busy?: boolean;
    className: string;
}) {
    const [ready, setReady] = useState(guardOnMount ? undefined : identity);
    const pressed = useRef<HTMLButtonElement | null>(null);
    useLayoutEffect(() => {
        if (ready === identity) return;
        setReady(undefined);
        const timer = window.setTimeout(() => setReady(identity), 500);
        return () => window.clearTimeout(timer);
    }, [identity, ready]);
    useLayoutEffect(() => {
        const interrupt = () => {
            pressed.current = null;
        };
        window.addEventListener('blur', interrupt);
        document.addEventListener('visibilitychange', interrupt);
        return () => {
            interrupt();
            window.removeEventListener('blur', interrupt);
            document.removeEventListener('visibilitychange', interrupt);
        };
    }, [identity, busy]);
    return (
        <fieldset
            key={busy ? 'busy' : identity}
            className={className}
            disabled={busy || ready !== identity}
            onPointerDownCapture={(event) => {
                pressed.current =
                    event.isPrimary && event.button === 0
                        ? (event.target as Element).closest('button:enabled')
                        : null;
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
