import type { Auth } from '@/types/auth';
import type { Team } from '@/types/teams';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            dashboardSession?: string;
            dashboard?: {
                revision: string;
                establishment: boolean;
                catalog: boolean;
                employees: boolean;
                invitations: boolean;
                terminals: boolean;
                terminalBranches: {
                    id: number;
                    name: string;
                    view: boolean;
                    revoke: boolean;
                    authorize: boolean;
                }[];
                roles: boolean;
                readOnly: boolean;
                binding: string;
            };
            auth: Auth;
            sidebarOpen: boolean;
            currentTeam: Team | null;
            teams: Team[];
            [key: string]: unknown;
        };
    }
}
