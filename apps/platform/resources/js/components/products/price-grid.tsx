import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';

/** Prices by price level id, then currency, as decimal strings ("2.50"). */
export type Prices = Record<string, Record<string, string>>;

/**
 * A grid of price inputs, one row per price level and one column per
 * currency (PRD-09, CUR-04). A worked-out price shows in grey where none
 * is typed; it is never stored. Errors are read under `errorPrefix`.
 */
export function PriceGrid({
    idPrefix,
    priceLevels,
    currencies,
    prices,
    workedOut,
    errors,
    errorPrefix,
    onChange,
}: {
    idPrefix: string;
    priceLevels: { id: string; name: string }[];
    currencies: string[];
    prices: Prices;
    workedOut?: Prices;
    errors: Record<string, string | undefined>;
    errorPrefix: string;
    onChange: (levelId: string, currency: string, value: string) => void;
}) {
    const fieldError =
        errors[errorPrefix] ??
        Object.entries(errors).find(
            ([key]) =>
                key.startsWith(`${errorPrefix}.`) &&
                key.split('.').length === errorPrefix.split('.').length + 1,
        )?.[1];

    return (
        <div className="space-y-1">
            <div className="overflow-x-auto">
                <table className="text-sm">
                    <thead>
                        <tr>
                            <th />
                            {currencies.map((currency) => (
                                <th
                                    key={currency}
                                    className="px-2 pb-1 text-left font-medium text-muted-foreground"
                                >
                                    {currency}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {priceLevels.map((level) => (
                            <tr key={level.id}>
                                <td className="pr-3 text-muted-foreground">
                                    {level.name}
                                </td>
                                {currencies.map((currency) => (
                                    <td key={currency} className="px-2 py-1">
                                        <Input
                                            id={`${idPrefix}-${level.id}-${currency}`}
                                            aria-label={`${level.name} ${currency}`}
                                            inputMode="decimal"
                                            className="w-28"
                                            placeholder={
                                                workedOut?.[level.id]?.[
                                                    currency
                                                ] ?? ''
                                            }
                                            value={
                                                prices[level.id]?.[currency] ??
                                                ''
                                            }
                                            onChange={(e) =>
                                                onChange(
                                                    level.id,
                                                    currency,
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[
                                                    `${errorPrefix}.${level.id}.${currency}`
                                                ]
                                            }
                                        />
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <InputError message={fieldError} />
        </div>
    );
}
