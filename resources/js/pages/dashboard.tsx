import { Head, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useDashboardTools } from '@/hooks/use-dashboard-tools';
import { restaurants } from '@/routes';

export default function Dashboard() {
    const { currentTeam } = usePage().props;
    const tools = useDashboardTools();
    return (
        <main className="w-full max-w-2xl space-y-6 p-6 md:p-10">
            <Head title="Dashboard" />
            <header className="space-y-2">
                <p className="text-sm font-medium text-muted-foreground">
                    Dashboard
                </p>
                <h1 className="text-3xl font-semibold tracking-tight wrap-anywhere">
                    {currentTeam!.name}
                </h1>
            </header>
            {tools.map(({ title, description, href, icon: Icon }) => (
                <a
                    key={href}
                    href={href}
                    className="flex items-center gap-4 rounded-xl border bg-card p-5 hover:bg-accent"
                >
                    <Icon className="size-5" />
                    <span className="flex-1">
                        <span className="font-medium">{title}</span>
                        <span className="block text-sm text-muted-foreground">
                            {description}
                        </span>
                    </span>
                    <ArrowRight className="size-4" />
                </a>
            ))}
            {!tools.length && (
                <p className="text-muted-foreground">
                    No management tools are available for your role yet.
                </p>
            )}
            <a
                className="text-sm underline underline-offset-4"
                href={restaurants.url()}
            >
                Choose another restaurant
            </a>
        </main>
    );
}
