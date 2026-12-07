import { Head, Link, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import AuthEntryLayout from '@/layouts/auth/auth-entry-layout';
import { dashboard, login, register } from '@/routes';
import { index as teams } from '@/routes/teams';

export default function Welcome() {
    const { auth, currentTeam } = usePage().props;

    return (
        <>
            <Head title="Welcome" />
            <AuthEntryLayout
                title={auth.user ? 'Welcome back' : 'Your restaurant workspace'}
                description={
                    auth.user
                        ? currentTeam
                            ? `Continue to the dashboard for ${currentTeam.name}.`
                            : 'Open team settings to select or create a team.'
                        : 'Sign in to open your dashboard, or create an account to get started.'
                }
            >
                <nav
                    aria-label="Get started"
                    className="flex flex-col gap-3 sm:flex-row"
                >
                    {auth.user ? (
                        <Button asChild className="min-h-11">
                            <a
                                href={
                                    currentTeam
                                        ? dashboard.url(currentTeam.slug)
                                        : teams.url()
                                }
                            >
                                {currentTeam
                                    ? 'Open dashboard'
                                    : 'Manage teams'}
                            </a>
                        </Button>
                    ) : (
                        <>
                            <Button asChild className="min-h-11">
                                <Link href={login()}>Sign in</Link>
                            </Button>
                            <Button
                                asChild
                                variant="outline"
                                className="min-h-11"
                            >
                                <Link href={register()}>Create account</Link>
                            </Button>
                        </>
                    )}
                </nav>
            </AuthEntryLayout>
        </>
    );
}
