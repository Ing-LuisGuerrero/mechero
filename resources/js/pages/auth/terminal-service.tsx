import { Head } from '@inertiajs/react';
import { ChevronRight, LockKeyhole, MapPin, Users } from 'lucide-react';
import ServiceWorkspace from '@/components/service-workspace';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTerminalScreen } from '@/hooks/use-terminal-screen';
import AuthEntryLayout from '@/layouts/auth/auth-entry-layout';

export default function TerminalService() {
    const {
        screen,
        employee,
        setSelected,
        pending,
        error,
        retry,
        change,
        saveSeating,
        orderRequest,
        accessCheck,
    } = useTerminalScreen();
    const actor = screen?.actor;

    if (actor) {
        return (
            <ServiceWorkspace
                key={actor.screen}
                restaurant={screen.restaurant}
                branch={screen.branch}
                employee={actor.name}
                sections={actor.sections}
                preparation={actor.preparation}
                terminalScreen={actor.screen}
                tables={actor.tables}
                canOpen={actor.canOpen}
                saveSeating={saveSeating}
                orderRequest={orderRequest}
                accessCheck={accessCheck}
            >
                <Head title="Terminal Service" />
                <div className="grid gap-1">
                    <div className="flex gap-1 sm:gap-2">
                        <Button
                            title="Lock"
                            className="sm:flex-1"
                            onClick={() =>
                                change('lock', { screen: actor.screen })
                            }
                        >
                            <LockKeyhole /> <span>Lock</span>
                        </Button>
                        <Button
                            variant="outline"
                            title="Switch employee"
                            className="sm:flex-1"
                            onClick={() =>
                                change('switch', { screen: actor.screen })
                            }
                        >
                            <Users /> <span>Switch employee</span>
                        </Button>
                    </div>
                    <p className="text-center text-xs text-muted-foreground">
                        <span aria-hidden className="sm:hidden">
                            Auto-lock: 2 min
                        </span>
                        <span className="max-sm:sr-only">
                            Locks after 2 minutes of inactivity.
                        </span>
                    </p>
                </div>
            </ServiceWorkspace>
        );
    }

    return (
        <AuthEntryLayout title="Service" description="Shared terminal">
            <Head title="Terminal Service" />
            {screen && (
                <p className="flex items-center gap-2 rounded-lg bg-muted px-4 py-3 text-sm font-medium wrap-anywhere">
                    <MapPin className="size-4 shrink-0" />
                    {screen.restaurant} · {screen.branch}
                </p>
            )}
            {!screen ? (
                retry ? (
                    <div className="grid gap-4">
                        <p role="alert">
                            Lock not confirmed. Keep this terminal attended.
                        </p>
                        <Button
                            onClick={() => change('lock', { screen: retry })}
                        >
                            Retry lock
                        </Button>
                    </div>
                ) : error ? (
                    <div className="grid gap-4">
                        <p role="alert">{error}</p>
                        <Button onClick={() => window.location.reload()}>
                            Check again
                        </Button>
                    </div>
                ) : (
                    <p role="status">
                        {pending === 'unlock'
                            ? 'Unlocking…'
                            : pending
                              ? 'Locking…'
                              : 'Checking access…'}
                    </p>
                )
            ) : employee ? (
                <form
                    autoComplete="off"
                    className="grid gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const input =
                            event.currentTarget.querySelector('input')!;
                        const pin = input.value;
                        input.value = '';
                        void change('unlock', {
                            selection: employee.selection,
                            service_pin: pin,
                        });
                    }}
                >
                    <h2 className="text-lg font-semibold wrap-anywhere">
                        {employee.name}
                    </h2>
                    <Label htmlFor="service-pin">Six-digit Service PIN</Label>
                    <Input
                        id="service-pin"
                        autoFocus
                        autoComplete="off"
                        type="password"
                        inputMode="numeric"
                        pattern="[0-9]{6}"
                        maxLength={6}
                        required
                        className="h-12 text-center tracking-[0.5em] md:text-xl"
                    />
                    <Button type="submit" className="h-12">
                        Unlock Service
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => setSelected('')}
                    >
                        Cancel
                    </Button>
                </form>
            ) : (
                <div className="space-y-3">
                    {error && (
                        <p role="alert" className="text-sm text-destructive">
                            {error}
                        </p>
                    )}
                    <h2 className="font-medium">
                        {screen.names.length
                            ? 'Select your name'
                            : 'No employees available'}
                    </h2>
                    <ul className="max-h-[45svh] divide-y overflow-auto rounded-lg border">
                        {screen.names.map(({ name, selection }) => (
                            <li key={selection}>
                                <button
                                    type="button"
                                    className="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-3 text-left wrap-anywhere hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
                                    onClick={() => setSelected(selection)}
                                >
                                    {name}
                                    <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {!employee && !pending && !retry && (
                <a
                    className="block text-center text-sm text-muted-foreground underline underline-offset-4"
                    href="/terminal"
                >
                    Terminal settings
                </a>
            )}
        </AuthEntryLayout>
    );
}
