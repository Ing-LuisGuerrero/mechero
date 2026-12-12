import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/establishment';

export type Currency = { code: string; digits: number } | null;

export default function PriceField({
    label,
    currency,
    restaurant,
    price,
    enteredCurrency,
    error,
    busy,
    onChange,
}: {
    label: string;
    currency: Currency;
    restaurant: string;
    price: string;
    enteredCurrency: string | null;
    error?: string;
    busy: boolean;
    onChange: (price: string) => void;
}) {
    const stale = price !== '' && enteredCurrency !== currency?.code;
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor="price">
                {label}
                {currency && ` (${currency.code})`}
            </Label>
            <Input
                id="price"
                aria-invalid={!!error || stale}
                aria-describedby="price-hint"
                type="number"
                inputMode="decimal"
                min="0"
                step={currency ? 10 ** -currency.digits : undefined}
                placeholder="Not set"
                value={stale ? '' : price}
                disabled={!currency}
                readOnly={busy}
                onChange={(event) => onChange(event.target.value)}
            />
            <div id="price-hint" className="text-sm text-muted-foreground">
                {!currency && (
                    <p>
                        Confirm a currency in{' '}
                        <a
                            className="underline"
                            href={index.url(restaurant)}
                            target="_blank"
                            rel="noreferrer"
                        >
                            Establishment
                        </a>
                        , then reload to add a price. You can save without one.
                    </p>
                )}
                {stale && (
                    <p>
                        The currency changed. Enter a new price or{' '}
                        <button
                            className="underline"
                            disabled={busy}
                            type="button"
                            onClick={() => onChange('')}
                        >
                            discard {enteredCurrency} {price}
                        </button>
                        .
                    </p>
                )}
                <InputError message={error} />
            </div>
        </div>
    );
}
