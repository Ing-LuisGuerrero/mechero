import { Head, Link, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import AuthEntryLayout from '@/layouts/auth/auth-entry-layout';
import { restaurants, login, register } from '@/routes';
import { index as teams } from '@/routes/teams';

export default function Welcome() {
    const { auth } = usePage().props;

    return (
        <>
            <Head title="Welcome" />
            <AuthEntryLayout
                title={auth.user ? 'Welcome back' : 'Your restaurant workspace'}
                description="Choose a restaurant or manage your account settings."
            >
                <nav
                    aria-label="Get started"
                    className="flex flex-col gap-3 sm:flex-row"
                >
                    {auth.user ? (
                        <>
                            <Button asChild className="min-h-11">
                                <a href={restaurants.url()}>Dashboard</a>
                            </Button>
                            <Button asChild className="min-h-11">
                                <a href={teams.url()}>Manage teams</a>
                            </Button>
                        </>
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
