import { Head, useForm, usePage } from '@inertiajs/react';
import {
    ArrowUpRight,
    Building2,
    ChevronRight,
    CircleCheck,
    Clock3,
    Contact,
    Globe2,
    MapPin,
    Pencil,
    Plus,
    Store,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    headquarters,
    rename,
    renameBranch,
    store,
} from '@/routes/establishment';
import { show } from '@/routes/menu';
import { CloseBranchDialog } from './establishment/availability-dialog';
import BranchService, {
    type ServiceSetup,
} from './establishment/branch-service';
import ClosedBranches, {
    type ClosedBranch,
} from './establishment/closed-branches';
import DetailsDialog, { type Details } from './establishment/details-dialog';
import HoursDialog, { type WeeklyHours } from './establishment/hours-dialog';
import RegionDialog, { type Region } from './establishment/region-dialog';
import RestaurantAvailability, {
    type RestaurantReview,
} from './establishment/restaurant-availability';

type Branch = ServiceSetup & {
    inherited: boolean;
    headquarters: boolean;
    closureRevision: string | null;
    location: Details | null;
    timeZone: string | null;
    hours: WeeklyHours | null;
    missing: string[];
};

type Edit =
    | { action: 'add' | 'restaurant' }
    | { action: 'branch' | 'move'; branch: Branch };

const states = {
    pending: 'Setup pending',
    active: 'Active',
    suspended: 'Suspended',
};

export default function Establishment({
    branches,
    closedBranches,
    availability,
    requiresMfa,
    revision,
    region,
    countries,
    currencies,
    currencyLocked,
    business,
    timeZones,
    countryZones,
    weekdays,
}: {
    branches: Branch[];
    closedBranches: ClosedBranch[];
    availability: RestaurantReview;
    requiresMfa: boolean;
    revision: string;
    region: Region;
    countries: Record<string, string>;
    currencies: Record<string, string>;
    currencyLocked: boolean;
    business: Details | null;
    timeZones: string[];
    countryZones: string[];
    weekdays: string[];
}) {
    const { props, flash } = usePage();
    const { currentTeam, dashboard, errors } = props;
    const renamedBranches = flash.renamedBranches as string[] | undefined;
    const [edit, setEdit] = useState<Edit>();
    const [closing, setClosing] = useState<Branch>();
    const [profile, setProfile] = useState<
        'region' | 'business' | { action: 'location' | 'hours'; branch: Branch }
    >();
    const restaurant = currentTeam!;
    const writable = !dashboard!.readOnly;
    const current = branches.find((branch) => branch.headquarters)!;
    const restaurantAvailability = (
        <RestaurantAvailability
            review={availability}
            requiresMfa={requiresMfa}
            branches={[
                ...branches.map(({ name, slug, state }) => ({
                    name,
                    slug,
                    status:
                        state === 'active'
                            ? 'Active → Suspended'
                            : states[state],
                })),
                ...closedBranches.map(({ name, slug }) => ({
                    name,
                    slug,
                    status: 'Closed',
                })),
            ]}
        />
    );

    return (
        <main className="mx-auto w-full max-w-5xl space-y-8 p-4 sm:p-6 lg:p-10">
            <Head title="Establishment" />
            <header className="space-y-2">
                <p className="text-sm font-medium text-muted-foreground">
                    Establishment
                </p>
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="text-3xl font-semibold tracking-tight wrap-anywhere">
                        {restaurant.name}
                    </h1>
                    {writable && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setEdit({ action: 'restaurant' })}
                        >
                            <Pencil /> Rename restaurant
                        </Button>
                    )}
                </div>
            </header>
            {errors.revision && (
                <p
                    role="alert"
                    className="rounded-lg border border-destructive p-3 text-sm text-destructive"
                >
                    {errors.revision}
                </p>
            )}
            {!writable && restaurantAvailability}
            {renamedBranches && (
                <div
                    role="status"
                    className="flex items-start gap-2 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200"
                >
                    <CircleCheck className="mt-0.5 size-4 shrink-0" />
                    <p className="wrap-anywhere">
                        {renamedBranches.length
                            ? `Updated the name for ${renamedBranches.map((slug) => `/${slug}`).join(', ')}.`
                            : 'All branches kept their custom names.'}{' '}
                        Menu links are unchanged.
                    </p>
                </div>
            )}
            <section
                aria-label="Restaurant settings"
                className="divide-y overflow-hidden rounded-xl border bg-card"
            >
                <button
                    type="button"
                    className="flex w-full items-center gap-3 p-4 text-left hover:bg-muted/50 focus-visible:outline-offset-[-3px] sm:p-5"
                    onClick={() => setProfile('region')}
                >
                    <Globe2 className="size-5 shrink-0 text-muted-foreground" />
                    <span className="flex-1 space-y-1">
                        <span className="block font-semibold">
                            Regional settings
                        </span>
                        <span className="block text-sm text-muted-foreground">
                            {region.country
                                ? countries[region.country]
                                : 'Country not set'}{' '}
                            ·{' '}
                            {region.currency ??
                                'Confirm a currency to add prices'}
                        </span>
                    </span>
                    <ChevronRight className="size-4 text-muted-foreground" />
                </button>
                <button
                    type="button"
                    className="flex w-full items-center gap-3 p-4 text-left hover:bg-muted/50 focus-visible:outline-offset-[-3px] sm:p-5"
                    onClick={() => setProfile('business')}
                >
                    <Contact className="size-5 shrink-0 text-muted-foreground" />
                    <span className="min-w-0 flex-1 space-y-1">
                        <span className="block font-semibold">
                            Contact and fiscal details
                        </span>
                        <span className="block text-sm wrap-anywhere text-muted-foreground">
                            {business?.email ??
                                business?.legal_name ??
                                'Optional · Shared by all branches'}
                        </span>
                    </span>
                    <ChevronRight className="size-4 text-muted-foreground" />
                </button>
            </section>
            {profile === 'business' && (
                <DetailsDialog
                    details={business}
                    revision={revision}
                    close={() => setProfile(undefined)}
                />
            )}
            {typeof profile === 'object' &&
                (profile.action === 'location' ? (
                    <DetailsDialog
                        details={profile.branch.location}
                        branch={{ ...profile.branch, timeZones, countryZones }}
                        revision={revision}
                        close={() => setProfile(undefined)}
                    />
                ) : (
                    <HoursDialog
                        branch={profile.branch}
                        weekdays={weekdays}
                        revision={revision}
                        close={() => setProfile(undefined)}
                    />
                ))}
            {profile === 'region' && (
                <RegionDialog
                    settings={region}
                    countries={countries}
                    currencies={currencies}
                    currencyLocked={currencyLocked}
                    revision={revision}
                    close={() => setProfile(undefined)}
                />
            )}
            <section aria-label="Branches" className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-xl font-semibold">
                        Branches{' '}
                        <span className="ml-1 text-base font-normal text-muted-foreground">
                            {branches.length}
                        </span>
                    </h2>
                    {writable && (
                        <Button onClick={() => setEdit({ action: 'add' })}>
                            <Plus /> Add branch
                        </Button>
                    )}
                </div>
                <ul className="divide-y overflow-hidden rounded-xl border bg-card">
                    {[
                        current,
                        ...branches.filter((branch) => !branch.headquarters),
                    ].map((branch) => (
                        <li
                            key={branch.slug}
                            className="flex flex-wrap items-center justify-between gap-4 p-4 sm:p-5"
                        >
                            <div className="flex min-w-0 items-start gap-3">
                                <span className="hidden rounded-lg bg-muted p-2 text-primary sm:block">
                                    {branch.headquarters ? (
                                        <Building2 className="size-5" />
                                    ) : (
                                        <MapPin className="size-5" />
                                    )}
                                </span>
                                <div className="min-w-0 space-y-1.5">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="font-semibold wrap-anywhere">
                                            {branch.name}
                                        </h3>
                                        {branch.headquarters && (
                                            <Badge variant="secondary">
                                                Headquarters
                                            </Badge>
                                        )}
                                    </div>
                                    <a
                                        className="inline-flex max-w-full items-center gap-1 text-sm text-primary underline-offset-4 hover:underline"
                                        href={show.url([
                                            restaurant.slug,
                                            branch.slug,
                                        ])}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        <span className="wrap-anywhere">
                                            /{restaurant.slug}/menu/
                                            {branch.slug}
                                        </span>
                                        <ArrowUpRight className="size-4 shrink-0" />
                                        <span className="sr-only">
                                            Open public menu in a new tab
                                        </span>
                                    </a>
                                    <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground">
                                        <span className="inline-flex items-center gap-1.5">
                                            <span
                                                className={`size-2 rounded-full ${branch.state === 'active' ? 'bg-emerald-600' : branch.state === 'pending' ? 'bg-amber-600' : 'bg-muted-foreground'}`}
                                            />
                                            {states[branch.state]}
                                        </span>
                                        <span aria-hidden="true">·</span>
                                        {branch.inherited
                                            ? 'Uses restaurant name'
                                            : 'Custom name'}
                                    </p>
                                </div>
                            </div>
                            {writable && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        aria-label={`Edit name for ${branch.slug}`}
                                        onClick={() =>
                                            setEdit({
                                                action: 'branch',
                                                branch,
                                            })
                                        }
                                    >
                                        Edit name
                                    </Button>
                                    {!branch.headquarters && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            aria-label={`Make ${branch.slug} headquarters`}
                                            onClick={() =>
                                                setEdit({
                                                    action: 'move',
                                                    branch,
                                                })
                                            }
                                        >
                                            Make headquarters
                                        </Button>
                                    )}
                                    {branch.closureRevision && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="text-muted-foreground hover:bg-destructive/10 hover:text-destructive"
                                            aria-label={`Close branch /${branch.slug}`}
                                            onClick={() => setClosing(branch)}
                                        >
                                            <Store /> Close branch
                                        </Button>
                                    )}
                                </div>
                            )}
                            <div className="flex w-full flex-wrap items-center justify-between gap-3 border-t pt-3">
                                <p className="min-w-0 text-sm text-muted-foreground sm:max-w-[55%]">
                                    {branch.missing.length
                                        ? `Missing: ${branch.missing.join(', ')}`
                                        : 'Profile complete'}
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        aria-label={`Branch details for ${branch.slug}`}
                                        onClick={() =>
                                            setProfile({
                                                action: 'location',
                                                branch,
                                            })
                                        }
                                    >
                                        <MapPin /> Branch details
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        aria-label={`Weekly hours for ${branch.slug}`}
                                        onClick={() =>
                                            setProfile({
                                                action: 'hours',
                                                branch,
                                            })
                                        }
                                    >
                                        <Clock3 /> Weekly hours
                                    </Button>
                                </div>
                            </div>
                            <BranchService
                                branch={branch}
                                revision={revision}
                            />
                        </li>
                    ))}
                </ul>
                <p className="text-sm text-muted-foreground">
                    Headquarters is an administrative label. Changing it won’t
                    affect branch operations.
                    {writable &&
                        ' To close headquarters, first make another branch headquarters.'}
                </p>
            </section>
            {closedBranches.length > 0 && (
                <ClosedBranches branches={closedBranches} />
            )}
            {writable && restaurantAvailability}
            {closing && writable && (
                <CloseBranchDialog
                    branch={closing}
                    state={states[closing.state]}
                    requiresMfa={requiresMfa}
                    close={() => setClosing(undefined)}
                />
            )}
            {edit && writable && (
                <EstablishmentDialog
                    edit={edit}
                    current={current}
                    revision={revision}
                    close={() => setEdit(undefined)}
                />
            )}
        </main>
    );
}

function EstablishmentDialog({
    edit,
    current,
    revision,
    close,
}: {
    edit: Edit;
    current: Branch;
    revision: string;
    close: () => void;
}) {
    const { currentTeam, dashboard } = usePage().props;
    const restaurant = currentTeam!;
    const branch = 'branch' in edit ? edit.branch : null;
    const adding = edit.action === 'add';
    const moving = edit.action === 'move';
    const shared = edit.action === 'restaurant';
    const form = useForm({
        revision,
        name: shared
            ? restaurant.name
            : branch && !branch.inherited
              ? branch.name
              : '',
        branch_slug: '',
    });
    const { processing, errors, data, setData } = form;
    const [inherit, setInherit] = useState(branch?.inherited ?? true);
    const title = {
        add: 'Add branch',
        restaurant: 'Rename restaurant',
        branch: 'Edit branch name',
        move: 'Change headquarters?',
    }[edit.action];

    function submit() {
        const target = adding
            ? store(restaurant.slug)
            : shared
              ? rename(restaurant.slug)
              : moving
                ? headquarters([restaurant.slug, branch!.slug])
                : renameBranch([restaurant.slug, branch!.slug]);
        form.transform((values) => ({
            revision: values.revision,
            ...(!moving && { name: !shared && inherit ? null : values.name }),
            ...(adding && { branch_slug: values.branch_slug }),
        }));
        form.submit(target, {
            headers: { 'X-Dashboard-Context': dashboard!.binding },
            preserveScroll: (page) => !page.props.errors.revision,
            onSuccess: close,
            onError: (errors) => {
                if (errors.revision) close();
            },
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader className="text-left">
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {adding &&
                            `This branch will join ${restaurant.name} with setup pending. It won’t be open for Service.`}
                        {shared &&
                            'Branches using the restaurant name will change with it. Custom names and menu links stay the same.'}
                        {edit.action === 'branch' &&
                            `Update the name for /${edit.branch.slug}. Its menu link will stay the same.`}
                        {moving &&
                            'Both branches will keep their settings, menu links and operating status.'}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    {edit.action === 'move' && (
                        <dl className="divide-y rounded-lg border bg-muted/40 px-4">
                            {[current, edit.branch].map((item) => (
                                <div key={item.slug} className="py-3">
                                    <dt className="text-sm text-muted-foreground">
                                        {item.headquarters
                                            ? 'Current headquarters'
                                            : 'New headquarters'}
                                    </dt>
                                    <dd className="font-medium wrap-anywhere">
                                        {item.name}{' '}
                                        <span className="font-normal text-muted-foreground">
                                            /{item.slug}
                                        </span>
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    )}
                    {adding && (
                        <div className="grid gap-2">
                            <Label htmlFor="branch_slug">
                                Permanent branch slug
                            </Label>
                            <Input
                                id="branch_slug"
                                placeholder="san-nicolas"
                                autoCapitalize="none"
                                maxLength={255}
                                required
                                readOnly={processing}
                                value={data.branch_slug}
                                onChange={(event) =>
                                    setData('branch_slug', event.target.value)
                                }
                                aria-invalid={!!errors.branch_slug}
                            />
                            <InputError message={errors.branch_slug} />
                            <p className="text-sm wrap-anywhere text-muted-foreground">
                                /{restaurant.slug}/menu/
                                {data.branch_slug || 'san-nicolas'}
                            </p>
                        </div>
                    )}
                    {!moving && !shared && (
                        <label className="flex items-start gap-2 text-sm wrap-anywhere">
                            <input
                                className="mt-0.5 size-4 shrink-0 accent-primary"
                                type="checkbox"
                                disabled={processing}
                                checked={inherit}
                                onChange={(event) =>
                                    setInherit(event.target.checked)
                                }
                            />
                            Use restaurant name: {restaurant.name}
                        </label>
                    )}
                    {!moving && (shared || !inherit) && (
                        <div className="grid gap-2">
                            <Label htmlFor="name">
                                {shared ? 'Restaurant name' : 'Branch name'}
                            </Label>
                            <Input
                                id="name"
                                maxLength={255}
                                value={data.name}
                                readOnly={processing}
                                onChange={(event) =>
                                    setData('name', event.target.value)
                                }
                                required
                                aria-invalid={!!errors.name}
                            />
                            <InputError message={errors.name} />
                        </div>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            disabled={processing}
                            onClick={close}
                        >
                            Cancel
                        </Button>
                        {adding ? (
                            <PendingActionButton
                                type="submit"
                                processing={processing}
                                disabled={!inherit && !data.name.trim()}
                                pendingLabel="Adding"
                                status="Adding branch"
                            >
                                Add branch
                            </PendingActionButton>
                        ) : moving ? (
                            <PendingActionButton
                                type="submit"
                                processing={processing}
                                pendingLabel="Changing"
                                status="Changing headquarters"
                            >
                                Change headquarters
                            </PendingActionButton>
                        ) : (
                            <SaveButton
                                data-test="establishment-save"
                                processing={processing}
                                disabled={
                                    shared
                                        ? data.name.trim() === restaurant.name
                                        : inherit
                                          ? branch?.inherited
                                          : !data.name.trim()
                                }
                            />
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
