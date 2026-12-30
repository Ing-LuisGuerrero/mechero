import {
    createContext,
    useLayoutEffect,
    useRef,
    useState,
    type ReactNode,
} from 'react';

export const Gesture = createContext('');

// Key list guards by position, not by item. A replacement needs the delay
// even if it was never rendered before. Changes to the same action's input
// or availability end the current gesture without moving focus.
export default function GuardedActions({
    children,
    identity,
    content,
    guardOnMount = true,
    busy = false,
    className,
}: {
    children: ReactNode;
    identity: string;
    content?: string;
    guardOnMount?: boolean;
    busy?: boolean;
    className: string;
}) {
    const [ready, setReady] = useState(guardOnMount ? undefined : identity);
    const pressed = useRef<HTMLButtonElement | null>(null);
    const space = useRef<HTMLButtonElement | null>(null);
    const disabled = busy || ready !== identity;
    const gesture = JSON.stringify([identity, content, disabled]);
    function interrupt() {
        pressed.current = null;
        space.current = null;
    }
    useLayoutEffect(() => {
        if (ready === identity) return;
        setReady(undefined);
        const timer = window.setTimeout(() => setReady(identity), 500);
        return () => window.clearTimeout(timer);
    }, [identity, ready]);
    useLayoutEffect(() => {
        window.addEventListener('blur', interrupt);
        document.addEventListener('visibilitychange', interrupt);
        return () => {
            interrupt();
            window.removeEventListener('blur', interrupt);
            document.removeEventListener('visibilitychange', interrupt);
        };
    }, [gesture]);
    return (
        <fieldset
            className={className}
            disabled={disabled}
            onBlurCapture={(event) => {
                const target: EventTarget = event.target;
                if (target === space.current || target === pressed.current)
                    interrupt();
            }}
            onKeyDownCapture={(event) => {
                if (event.key === 'Escape') interrupt();
                if (!(event.target instanceof HTMLButtonElement)) return;
                if (
                    event.repeat &&
                    (event.key === ' ' || event.key === 'Enter')
                ) {
                    event.preventDefault();
                } else if (event.key === ' ') space.current = event.target;
            }}
            onKeyUpCapture={(event) => {
                if (
                    event.key !== ' ' ||
                    !(event.target instanceof HTMLButtonElement)
                )
                    return;
                // Prevent only this key's trailing browser click. An independent
                // assistive activation need not have a preceding keydown.
                if (space.current !== event.target) event.preventDefault();
                space.current = null;
            }}
            onPointerDownCapture={(event) => {
                pressed.current =
                    event.isPrimary && event.button === 0
                        ? (event.target as Element).closest('button:enabled')
                        : null;
            }}
            onPointerCancelCapture={interrupt}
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
            <Gesture value={gesture}>{children}</Gesture>
        </fieldset>
    );
}
