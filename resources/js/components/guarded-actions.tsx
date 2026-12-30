import {
    createContext,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import { flushSync } from 'react-dom';

export const Gesture = createContext('');

const delay = 500;
type Region = {
    identity: string;
    left: number;
    right: number;
    top: number;
    bottom: number;
};

// Compare the buttons the user could reach, not list positions. The list's
// scrollport can move with its drawer, or clamp its scroll after a removal.
function actionList(viewport: HTMLElement) {
    const rows = new Map<
        HTMLFieldSetElement,
        { identity: string; wait: (until: number) => void }
    >();
    const deadlines = new Map<string, number>();
    let previous: Region[] = [];
    let emptySince: number | undefined;
    let scheduled = false;

    function measure(compare: boolean) {
        const now = performance.now();
        if (!rows.size) {
            // A hidden list has not shown the user an empty position.
            if (viewport.getClientRects().length) emptySince ??= now;
            viewport.removeEventListener('scroll', baseline);
            viewport.removeEventListener('pointerdown', baseline, true);
            return;
        }
        if (emptySince !== undefined && now - emptySince >= delay)
            previous = [];
        emptySince = undefined;
        const bounds = viewport.getBoundingClientRect();
        const current: Region[] = [];
        for (const [field, { identity, wait }] of rows) {
            for (const button of field.querySelectorAll('button')) {
                const box = button.getBoundingClientRect();
                const left = Math.max(box.left, bounds.left) - bounds.left;
                const right = Math.min(box.right, bounds.right) - bounds.left;
                const top = Math.max(box.top, bounds.top) - bounds.top;
                const bottom = Math.min(box.bottom, bounds.bottom) - bounds.top;
                if (right <= left || bottom <= top) continue;
                current.push({ identity, left, right, top, bottom });
                if (
                    compare &&
                    previous.some(
                        (old) =>
                            old.identity !== identity &&
                            old.left < right &&
                            old.right > left &&
                            old.top < bottom &&
                            old.bottom > top,
                    )
                )
                    deadlines.set(identity, now + delay);
            }
            const until = deadlines.get(identity);
            if (compare && until && until > now) wait(until);
        }
        previous = current;
        for (const [id, until] of deadlines)
            if (until <= now) deadlines.delete(id);
    }

    // Sample once after all siblings and the parent's scroll restoration have
    // committed. Ordinary scrolling only moves the baseline, never starts a wait.
    function schedule() {
        if (scheduled) return;
        scheduled = true;
        void Promise.resolve().then(() => {
            scheduled = false;
            // Commit disabled before another input task can target a new row.
            flushSync(() => measure(true));
        });
    }
    const baseline = () => measure(false);
    return (
        field: HTMLFieldSetElement,
        identity: string,
        wait: (until: number) => void,
    ) => {
        if (!rows.size) {
            viewport.addEventListener('scroll', baseline);
            viewport.addEventListener('pointerdown', baseline, true);
        }
        rows.set(field, { identity, wait });
        schedule();
        return () => {
            rows.delete(field);
            schedule();
        };
    };
}

type Lists = WeakMap<HTMLFieldSetElement, ReturnType<typeof actionList>>;
const ActionLists = createContext<Lists | null>(null);

export function ServiceActions({ children }: { children: ReactNode }) {
    const [lists] = useState<Lists>(() => new WeakMap());
    return <ActionLists value={lists}>{children}</ActionLists>;
}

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
    const lists = useContext(ActionLists);
    const field = useRef<HTMLFieldSetElement>(null);
    const [until, wait] = useState(0);
    const [ready, setReady] = useState(guardOnMount ? undefined : identity);
    const pressed = useRef<HTMLButtonElement | null>(null);
    const space = useRef<HTMLButtonElement | null>(null);
    const disabled = busy || ready !== identity || until !== 0;
    const gesture = JSON.stringify([identity, content, disabled]);
    function interrupt() {
        pressed.current = null;
        space.current = null;
    }
    useLayoutEffect(() => {
        const group = field.current!;
        const list = group.parentElement?.closest('fieldset');
        if (guardOnMount || !list || !lists) return;
        let register = lists.get(list);
        if (!register) {
            register = actionList(list.parentElement!);
            lists.set(list, register);
        }
        return register(group, identity, wait);
    });
    useLayoutEffect(() => {
        if (!until) return;
        const timer = window.setTimeout(
            () => wait(0),
            Math.ceil(until - performance.now()),
        );
        return () => window.clearTimeout(timer);
    }, [until]);
    useLayoutEffect(() => {
        if (ready === identity) return;
        setReady(undefined);
        const timer = window.setTimeout(() => setReady(identity), delay);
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
            ref={field}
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
                if (event.key === ' ' && !event.repeat)
                    space.current = event.target;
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
