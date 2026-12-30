import {
    type RefObject,
    useLayoutEffect,
    useRef,
    type FocusEvent,
    type PointerEvent,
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
        const pending = new AbortController();
        const observer = new MutationObserver(resume);
        function stop() {
            pending.abort();
            observer.disconnect();
        }
        function abandon() {
            stop();
            last.current = undefined;
            restore.current = null;
        }
        function resume() {
            if (pending.signal.aborted) return;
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
        queueMicrotask(() => {
            resume();
            // While a guard delays focus, navigation anywhere takes priority.
            if (pending.signal.aborted) return;
            for (const event of ['pointerdown', 'keydown', 'focusin'])
                document.addEventListener(event, abandon, {
                    capture: true,
                    signal: pending.signal,
                });
        });
        return stop;
    }, [paused, fallback]);

    return {
        onPointerDownCapture({ target }: PointerEvent<HTMLElement>) {
            if (paused) return;
            restore.current = null;
            const active = document.activeElement;
            if (!(target instanceof Element && active?.contains(target)))
                last.current = undefined;
        },
        onFocusCapture({ target }: FocusEvent<HTMLElement>) {
            if (!paused && !restore.current)
                last.current = target.dataset.serviceFocus;
        },
    };
}
