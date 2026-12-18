import { useForm } from '@inertiajs/react';
import { region } from '@/routes/establishment';
import ProfileDialog, {
    ProfileSelect,
    useProfileSubmission,
} from './profile-dialog';

export type Region = {
    country: string | null;
    currency: string | null;
    language: string | null;
    date_format: string | null;
    clock: string | null;
};

function suggestions(country: string) {
    const locale = new Intl.Locale(`und-${country}`).maximize();
    const date = new Intl.DateTimeFormat(locale, { dateStyle: 'short' })
        .formatToParts()
        .find((part) => part.type !== 'literal')?.type;
    const twelve = new Intl.DateTimeFormat(locale, {
        hour: 'numeric',
    }).resolvedOptions().hour12;
    return {
        language: locale.language === 'es' ? 'es' : 'en',
        date_format:
            date === 'day'
                ? 'DD/MM/YYYY'
                : date === 'year'
                  ? 'YYYY-MM-DD'
                  : 'MM/DD/YYYY',
        clock: twelve ? '12' : '24',
    };
}

export default function RegionDialog({
    settings,
    countries,
    currencies,
    currencyLocked,
    revision,
    close,
}: {
    settings: Region;
    countries: Record<string, string>;
    currencies: Record<string, string>;
    currencyLocked: boolean;
    revision: string;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const form = useForm({ revision, ...settings });
    const { data, setData, errors, processing } = form;
    const codes = Object.fromEntries(
        Object.entries(currencies)
            .sort(([a], [b]) => a.localeCompare(b))
            .map(([code, name]) => [code, `${code} · ${name}`]),
    );
    form.transform((values) => ({
        ...values,
        currency: currencyLocked ? settings.currency : values.currency,
    }));
    return (
        <ProfileDialog
            title="Regional settings"
            description="All branches use these settings. You can save the currency before choosing a country."
            close={close}
            processing={processing}
            dirty={form.isDirty}
            submit={() => form.submit(region(restaurant), options)}
        >
            <ProfileSelect
                label="Country"
                placeholder="Choose a country"
                options={countries}
                disabled={processing}
                value={data.country}
                error={errors.country}
                onChange={(country) => {
                    if (!country) return setData('country', null);
                    const defaults = suggestions(country);
                    setData({
                        ...data,
                        country,
                        language: settings.language
                            ? data.language
                            : defaults.language,
                        date_format: settings.date_format
                            ? data.date_format
                            : defaults.date_format,
                        clock: settings.clock ? data.clock : defaults.clock,
                    });
                }}
            />
            <div className="space-y-2">
                <ProfileSelect
                    label="Currency"
                    placeholder="Choose a currency"
                    options={codes}
                    disabled={processing || currencyLocked}
                    value={currencyLocked ? settings.currency : data.currency}
                    error={errors.currency}
                    onChange={(currency) => setData('currency', currency)}
                />
                <p className="text-sm text-muted-foreground">
                    {currencyLocked
                        ? 'Catalog prices or items on open bills prevent currency changes.'
                        : data.currency
                          ? `Saving confirms ${data.currency} for all menu prices. Catalog prices or items on open bills will lock this currency.`
                          : 'Confirm a currency before saving the first price, including zero.'}
                </p>
            </div>
            <div className="grid gap-4 border-t pt-4 sm:grid-cols-2">
                <div className="sm:col-span-2">
                    <ProfileSelect
                        label="Default language"
                        options={{ en: 'English', es: 'Spanish' }}
                        disabled={processing}
                        value={data.language}
                        error={errors.language}
                        onChange={(value) => setData('language', value)}
                    />
                </div>
                <ProfileSelect
                    label="Date format"
                    options={{
                        'DD/MM/YYYY': 'DD/MM/YYYY',
                        'MM/DD/YYYY': 'MM/DD/YYYY',
                        'YYYY-MM-DD': 'YYYY-MM-DD',
                    }}
                    disabled={processing}
                    value={data.date_format}
                    error={errors.date_format}
                    onChange={(value) => setData('date_format', value)}
                />
                <ProfileSelect
                    label="Clock"
                    options={{
                        '12': '12-hour · 2:30 PM',
                        '24': '24-hour · 14:30',
                    }}
                    disabled={processing}
                    value={data.clock}
                    error={errors.clock}
                    onChange={(value) => setData('clock', value)}
                />
            </div>
        </ProfileDialog>
    );
}
