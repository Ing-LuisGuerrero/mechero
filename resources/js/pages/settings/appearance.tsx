import { Head } from '@inertiajs/react';
import { Monitor, Moon, Sun } from 'lucide-react';
import { useAppearance } from '@/hooks/use-appearance';
import { edit as editAppearance } from '@/routes/appearance';

const themes = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'System', icon: Monitor },
] as const;

export default function Appearance() {
    const { appearance, updateAppearance } = useAppearance();

    return (
        <>
            <Head title="Appearance settings" />

            <section
                aria-labelledby="appearance-heading"
                className="space-y-6 rounded-xl border bg-card p-5 sm:p-6"
            >
                <header className="space-y-1">
                    <h1
                        id="appearance-heading"
                        className="text-2xl font-semibold tracking-tight"
                    >
                        Appearance
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Choose how Mechero looks in this browser.
                    </p>
                </header>
                <fieldset className="min-w-0" aria-describedby="theme-hint">
                    <legend className="text-base font-medium">
                        Color theme
                    </legend>
                    <p
                        id="theme-hint"
                        className="mt-1 text-sm text-muted-foreground"
                    >
                        Changes apply immediately. System follows your device’s
                        appearance.
                    </p>
                    <div className="mt-4 grid gap-2 sm:grid-cols-3">
                        {themes.map(({ value, label, icon: Icon }) => (
                            <label
                                key={value}
                                className="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border bg-background px-3 py-2 text-sm font-medium hover:bg-muted has-checked:border-primary has-checked:bg-muted has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ring"
                            >
                                <Icon
                                    aria-hidden="true"
                                    className="size-4 shrink-0 text-muted-foreground"
                                />
                                {label}
                                <input
                                    type="radio"
                                    name="appearance"
                                    value={value}
                                    checked={appearance === value}
                                    onChange={() => updateAppearance(value)}
                                    className="ml-auto size-4 accent-primary"
                                />
                            </label>
                        ))}
                    </div>
                </fieldset>
            </section>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance settings',
            href: editAppearance(),
        },
    ],
};
