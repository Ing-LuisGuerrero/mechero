import { Crown } from 'lucide-react';
import type { ReactNode } from 'react';
import type { Role } from '@/components/role-details';
import type { ServiceSources } from '@/components/service-matrix';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';

export type Employee = {
    membership_id: number;
    name: string;
    status: 'active' | 'inactive' | 'terminated';
    role_state: 'current' | 'historical';
    roles: Role[];
    serviceSources?: ServiceSources;
};

const avatarColors = [
    'bg-[#f5ddc8] text-[#8e4325]',
    'bg-[#e1e6d3] text-[#435d3c]',
    'bg-[#e3e5f1] text-[#505484]',
    'bg-[#ebdce4] text-[#864a63]',
    'bg-[#d6e8e4] text-[#34605c]',
];

export function EmployeeIdentity({
    employee,
    owner,
    profile = false,
    children,
}: {
    employee: Employee;
    owner: boolean;
    profile?: boolean;
    children: ReactNode;
}) {
    const initials = useInitials();
    const Wrapper = profile ? 'div' : 'span';
    const Name = profile ? 'h2' : 'span';
    return (
        <Wrapper
            className={cn(
                'flex min-w-0 items-center gap-2.5',
                profile && '@min-[23rem]/profile:gap-3.5',
            )}
        >
            <span
                aria-hidden="true"
                className={cn(
                    'grid shrink-0 place-items-center rounded-full font-semibold',
                    profile
                        ? 'size-12 text-lg @min-[23rem]/profile:size-14 @min-[23rem]/profile:text-xl'
                        : 'size-8 text-xs',
                    owner
                        ? 'bg-[#f3e4bb] text-[#7c581b]'
                        : avatarColors[
                              employee.membership_id % avatarColors.length
                          ],
                )}
            >
                {initials(employee.name)}
            </span>
            <Wrapper className="grid min-w-0 gap-0.5 wrap-anywhere">
                <Name
                    className={cn(
                        'font-semibold tracking-tight',
                        profile
                            ? 'text-2xl'
                            : 'group-hover:underline group-aria-expanded:text-primary',
                    )}
                >
                    {employee.name}
                    {owner && (
                        <Crown
                            aria-label="Restaurant owner"
                            className="ml-1 inline size-[1em] align-text-top text-amber-700 dark:text-amber-400"
                        />
                    )}
                </Name>
                {children}
            </Wrapper>
        </Wrapper>
    );
}

const statusColors = {
    active: 'bg-[#e7f2e9] text-[#286346] dark:bg-emerald-950 dark:text-emerald-300',
    inactive:
        'bg-[#fbefd9] text-[#8b5819] dark:bg-amber-950 dark:text-amber-300',
    terminated: 'bg-muted/60 text-muted-foreground',
};

export function EmploymentStatus({ status }: { status: Employee['status'] }) {
    return (
        <span
            className={cn(
                'inline-flex w-fit items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold capitalize',
                statusColors[status],
            )}
        >
            <span className="size-1.5 rounded-full bg-current opacity-85" />
            {status}
        </span>
    );
}
