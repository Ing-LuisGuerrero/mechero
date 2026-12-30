import {
    type RefObject,
    useLayoutEffect,
    useRef,
    type FocusEvent,
} from 'react';

// Drawers may remount in a portal after a check. Keep the identity of the
// field or decision, never a DOM node or the state of a confirmation gesture.
export function useServiceFocus(
    paused: boolean,
    fallback?: RefObject<HTMLElement | null>,
) {
    const last = useRef<string>(undefined);
    const restore = useRef<{ key?: string; selection?: [number, number] }>(
        null,
    );

    useLayoutEffect(() => {
        // The access dialog can close while the bill is still stale. Track
        // input across the document, not focus shifts from remounting drawers.
        function navigate(event: PointerEvent | KeyboardEvent) {
            const { target } = event;
            if (
                document.body.inert ||
                (target instanceof Element &&
                    target.closest('[data-access-check]'))
            )
                return;
            if (!restore.current) {
                if (event instanceof KeyboardEvent) {
                    if (event.key !== 'Tab') return;
                } else if (
                    target instanceof Node &&
                    document.activeElement !== document.body &&
                    document.activeElement?.contains(target)
                )
                    return;
            }
            last.current = undefined;
            restore.current = null;
        }
        document.addEventListener('pointerdown', navigate, true);
        document.addEventListener('keydown', navigate, true);
        return () => {
            document.removeEventListener('pointerdown', navigate, true);
            document.removeEventListener('keydown', navigate, true);
        };
    }, []);

    useLayoutEffect(() => {
        if (paused && restore.current) return;
        const key = paused ? last.current : restore.current?.key;
        if (!paused && !restore.current) return;
        const control = key
            ? document.querySelector<HTMLElement>(
                  `[data-service-focus="${CSS.escape(key)}"]`,
              )
            : null;
        if (paused) {
            restore.current = { key };
            if (
                (control instanceof HTMLInputElement ||
                    control instanceof HTMLTextAreaElement) &&
                control.selectionStart !== null &&
                control.selectionEnd !== null
            )
                restore.current.selection = [
                    control.selectionStart,
                    control.selectionEnd,
                ];
            return;
        }
        const selection = restore.current?.selection;
        let stopped = false;
        const observer = new MutationObserver(resume);
        function stop() {
            stopped = true;
            observer.disconnect();
        }
        function resume() {
            if (stopped) return;
            if (
                control?.isConnected &&
                control.matches(':disabled') &&
                restore.current
            )
                return;
            stop();
            if (!restore.current) return;
            restore.current = null;
            last.current = undefined;
            if (!control?.isConnected) {
                if (document.activeElement === document.body)
                    fallback?.current?.focus({ preventScroll: true });
                return;
            }
            control.focus({ preventScroll: true });
            if (document.activeElement === control) last.current = key;
            if (
                selection &&
                (control instanceof HTMLInputElement ||
                    control instanceof HTMLTextAreaElement)
            )
                control.setSelectionRange(...selection);
        }
        observer.observe(document.body, {
            subtree: true,
            childList: true,
            attributeFilter: ['disabled'],
        });
        // List guards measure the committed layout before the next input task.
        // Do not briefly focus a button that is about to become disabled.
        queueMicrotask(resume);
        return stop;
    }, [paused, fallback]);

    return {
        onFocusCapture({ target }: FocusEvent<HTMLElement>) {
            if (!paused && !restore.current)
                last.current = target.dataset.serviceFocus;
        },
    };
}
