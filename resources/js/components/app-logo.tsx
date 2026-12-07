import { usePage } from '@inertiajs/react';

import AppLogoIcon from '@/components/app-logo-icon';

export default function AppLogo() {
    const { name } = usePage().props;

    return (
        <>
            <span className="grid size-8 shrink-0 place-items-center text-primary">
                <AppLogoIcon className="size-5" />
            </span>
            <span className="truncate text-lg font-semibold tracking-tight group-data-[collapsible=icon]:sr-only">
                {name}
            </span>
        </>
    );
}
