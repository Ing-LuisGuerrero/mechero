import { useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { business, location } from '@/routes/establishment';
import ProfileDialog, {
    ProfileSelect,
    useProfileSubmission,
} from './profile-dialog';

export type Details = Record<string, string | null>;

type Field = {
    name: string;
    label: string;
    type?: 'tel' | 'email' | 'url' | 'number' | 'textarea';
};

const contact: Field[] = [
    { name: 'email', label: 'Restaurant email', type: 'email' },
    { name: 'phone', label: 'Corporate phone', type: 'tel' },
    { name: 'website', label: 'Website', type: 'url' },
];
const fiscal: Field[] = [
    { name: 'legal_name', label: 'Legal name' },
    { name: 'tax_id', label: 'Tax ID' },
    { name: 'fiscal_address', label: 'Fiscal address', type: 'textarea' },
];
const address: Field[] = [
    { name: 'city', label: 'City or locality' },
    {
        name: 'address',
        label: 'Street address or directions',
        type: 'textarea',
    },
];
const optional: Field[] = [
    { name: 'phone', label: 'Service phone', type: 'tel' },
    { name: 'email', label: 'Branch email', type: 'email' },
    { name: 'unit', label: 'Unit or floor' },
    { name: 'neighborhood', label: 'Neighborhood' },
    { name: 'region', label: 'State or region' },
    { name: 'postal_code', label: 'Postal code' },
    { name: 'latitude', label: 'Latitude', type: 'number' },
    { name: 'longitude', label: 'Longitude', type: 'number' },
];

type Props = {
    revision: string;
    close: () => void;
    details: Details | null;
    branch?: {
        slug: string;
        timeZone: string | null;
        timeZones: string[];
        countryZones: string[];
    };
};

export default function DetailsDialog({
    revision,
    details,
    branch,
    close,
}: Props) {
    const { restaurant, options } = useProfileSubmission(close);
    const form = useForm<Details>({
        revision,
        ...(branch && { latitude: null, longitude: null }),
        ...details,
        ...(branch && { time_zone: branch.timeZone }),
    });
    const { data, setData, errors, processing } = form;
    const target = branch
        ? location([restaurant, branch.slug])
        : business(restaurant);
    function field({ name, label, type }: Field) {
        const props = {
            id: name,
            value: data[name] ?? '',
            readOnly: processing,
            'aria-invalid': !!errors[name],
            autoComplete: 'off',
        };
        return (
            <div className="grid min-w-0 gap-2" key={name}>
                <Label htmlFor={name}>{label}</Label>
                {type === 'textarea' ? (
                    <textarea
                        {...props}
                        className="min-h-20 w-full rounded-md border border-input px-3 py-2 shadow-xs sm:text-sm"
                        maxLength={1000}
                        onChange={(e) => setData(name, e.target.value)}
                    />
                ) : (
                    <Input
                        {...props}
                        type={type}
                        step={type === 'number' ? 'any' : undefined}
                        placeholder={type === 'url' ? 'https://' : undefined}
                        onChange={(e) => setData(name, e.target.value)}
                    />
                )}
                <InputError message={errors[name]} />
            </div>
        );
    }
    return (
        <ProfileDialog
            title={
                branch
                    ? `Branch details · /${branch.slug}`
                    : 'Contact and fiscal details'
            }
            description={
                branch
                    ? 'You can save a partial address. Saving these details won’t publish them on the menu.'
                    : 'These optional details apply to every branch. Use the restaurant’s contact information.'
            }
            processing={processing}
            dirty={form.isDirty}
            submit={() => form.submit(target, options)}
            close={close}
        >
            {branch ? (
                <>
                    {address.map(field)}
                    <BranchTimeZone
                        {...branch}
                        value={data.time_zone}
                        error={errors.time_zone}
                        disabled={processing}
                        onChange={(zone) => setData('time_zone', zone)}
                    />
                    <div className="space-y-3 border-t pt-4">
                        <h3 className="text-sm font-semibold">
                            Optional details
                        </h3>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {optional.map(field)}
                        </div>
                    </div>
                </>
            ) : (
                <>
                    {contact.map(field)}
                    <h3 className="border-t pt-4 text-sm font-semibold">
                        Shared fiscal identity
                    </h3>
                    {fiscal.map(field)}
                </>
            )}
        </ProfileDialog>
    );
}

function BranchTimeZone({
    timeZones,
    countryZones,
    value,
    disabled,
    onChange,
    error,
}: {
    timeZones: string[];
    countryZones: string[];
    value: string | null;
    disabled: boolean;
    onChange: (zone: string | null) => void;
    error?: string;
}) {
    const local = Intl.DateTimeFormat().resolvedOptions().timeZone;
    const suggestions = countryZones.length
        ? countryZones
        : timeZones.includes(local)
          ? [local]
          : [];
    const zones = [...new Set([...suggestions, ...timeZones])];
    const suggested = suggestions.includes(local)
        ? local
        : suggestions.length === 1
          ? suggestions[0]
          : null;
    return (
        <div className="space-y-2">
            <ProfileSelect
                label="Local time zone"
                placeholder="Choose a time zone"
                value={value}
                disabled={disabled}
                onChange={onChange}
                error={error}
                options={Object.fromEntries(
                    zones.map((zone) => [zone, zone.replaceAll('_', ' ')]),
                )}
            />
            {!value && suggestions.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {suggested ? (
                        <button
                            type="button"
                            className="text-primary underline underline-offset-4"
                            disabled={disabled}
                            onClick={() => onChange(suggested)}
                        >
                            Use {suggested.replaceAll('_', ' ')}
                        </button>
                    ) : (
                        'Time zones for your country appear first.'
                    )}
                </p>
            )}
        </div>
    );
}
