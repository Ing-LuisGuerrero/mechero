import { useLayoutEffect, useRef, type FocusEvent } from 'react';

// Drawers may remount in a portal after a check. Keep the identity of the
// field or decision, never a DOM node or the state of a confirmation gesture.
export function useServiceFocus(paused: boolean) {
    const last = useRef<string>(undefined);
    const restore = useRef<{ key: string; selection?: [number, number] }>(null);

    useLayoutEffect(() => {
        const key = paused ? last.current : restore.current?.key;
        if (!key) return;
        const control = document.querySelector<HTMLElement>(
            `[data-service-focus="${CSS.escape(key)}"]`,
        );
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
        restore.current = null;
        last.current = undefined;
        if (!control || control.matches(':disabled')) return;
        control.focus({ preventScroll: true });
        if (
            selection &&
            (control instanceof HTMLInputElement ||
                control instanceof HTMLTextAreaElement)
        )
            control.setSelectionRange(...selection);
    }, [paused]);

    return {
        onFocusCapture({ target }: FocusEvent<HTMLElement>) {
            if (!paused && !restore.current)
                last.current = target.dataset.serviceFocus;
        },
    };
}
