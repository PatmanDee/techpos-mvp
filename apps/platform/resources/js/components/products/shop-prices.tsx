import InputError from '@/components/input-error';
import { PriceGrid, type Prices } from '@/components/products/price-grid';
import { useTrans } from '@/hooks/use-trans';

/** LOC-01: a shop's own prices, by shop id, then level id, then currency. */
export type ShopPrices = Record<string, Prices>;

export type Shop = { id: string; name: string; code: string };

/**
 * Prices of particular shops (LOC-01, ADR 0021), folded away by default. A
 * shop's price replaces the business price for that level and currency in
 * that shop only; the business price shows in grey where none is typed.
 * Shown only when the business has two or more shops.
 */
export function ShopPricesFields({
    idPrefix,
    shops,
    priceLevels,
    currencies,
    businessPrices,
    value,
    errors,
    errorPrefix,
    onChange,
}: {
    idPrefix: string;
    shops: Shop[];
    priceLevels: { id: string; name: string }[];
    currencies: string[];
    businessPrices: Prices;
    value: ShopPrices;
    errors: Record<string, string | undefined>;
    errorPrefix: string;
    onChange: (value: ShopPrices) => void;
}) {
    const { t } = useTrans();

    if (shops.length === 0) {
        return null;
    }

    const typed = Object.values(value).reduce(
        (count, prices) =>
            count +
            Object.values(prices).reduce(
                (inLevel, byCurrency) =>
                    inLevel +
                    Object.values(byCurrency).filter((amount) => amount !== '')
                        .length,
                0,
            ),
        0,
    );
    const hasError = Object.keys(errors).some((key) =>
        key.startsWith(errorPrefix),
    );

    return (
        <details
            className="rounded-md border p-3"
            open={typed > 0 || hasError}
            data-test="shop-prices"
        >
            <summary className="cursor-pointer text-sm font-medium">
                {t('backoffice.products.shop_prices')}
                {typed > 0 &&
                    ` · ${t('backoffice.products.shop_prices_count', { count: typed })}`}
            </summary>
            <p className="mt-2 text-xs text-muted-foreground">
                {t('backoffice.products.shop_prices_hint')}
            </p>
            <InputError message={errors[errorPrefix]} />
            <div className="mt-3 space-y-4">
                {shops.map((shop) => (
                    <div key={shop.id} className="space-y-1">
                        <div className="text-sm">
                            {shop.name}{' '}
                            <span className="text-muted-foreground">
                                ({shop.code})
                            </span>
                        </div>
                        <PriceGrid
                            idPrefix={`${idPrefix}-${shop.id}`}
                            priceLevels={priceLevels}
                            currencies={currencies}
                            prices={value[shop.id] ?? {}}
                            workedOut={businessPrices}
                            errors={errors}
                            errorPrefix={`${errorPrefix}.${shop.id}`}
                            onChange={(levelId, currency, amount) => {
                                const prices = value[shop.id] ?? {};
                                onChange({
                                    ...value,
                                    [shop.id]: {
                                        ...prices,
                                        [levelId]: {
                                            ...prices[levelId],
                                            [currency]: amount,
                                        },
                                    },
                                });
                            }}
                        />
                    </div>
                ))}
            </div>
        </details>
    );
}
