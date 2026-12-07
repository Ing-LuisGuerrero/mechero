import { Link } from '@inertiajs/react';
import AppLogo from '@/components/app-logo';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthEntryLayout({
    title,
    description,
    children,
}: AuthLayoutProps) {
    return (
        <main className="grid min-h-svh place-items-center bg-background px-4 py-8 text-foreground">
            <div className="w-full max-w-md space-y-5">
                <Link
                    href={home()}
                    className="inline-flex items-center gap-1 rounded-md focus-visible:outline-ring"
                >
                    <AppLogo />
                </Link>
                <section
                    aria-labelledby="auth-title"
                    className="space-y-6 rounded-xl border bg-card p-5 sm:p-8"
                >
                    <header className="space-y-1">
                        <h1
                            id="auth-title"
                            className="text-2xl font-semibold tracking-tight"
                        >
                            {title}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {description}
                        </p>
                    </header>
                    {children}
                </section>
            </div>
        </main>
    );
}
