import { Hash, PackageOpen, Plus, Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { Barcodes } from '@/components/products/barcodes';
import { MarginNote, type Margin } from '@/components/products/margin-note';
import { PriceGrid, type Prices } from '@/components/products/price-grid';
import {
    ShopPricesFields,
    type Shop,
    type ShopPrices,
} from '@/components/products/shop-prices';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';

/** A pack as the form edits it (PRD-03, ADR 0020); the factor is a decimal string. */
export type Pack = {
    id?: string;
    name: string;
    factor: string;
    sold: boolean;
    bought: boolean;
    barcodes: string[];
    prices: Prices;
    shop_prices: ShopPrices;
};

/** What the server says about a saved pack: its worked-out prices and margin. */
export type SavedPackInfo = { worked_out: Prices; margin: Margin | null };

export const emptyPack = (): Pack => ({
    name: '',
    factor: '',
    sold: true,
    bought: true,
    barcodes: [],
    prices: {},
    shop_prices: {},
});

/**
 * The packs of one variant (PRD-03): cases, trays or bags of `factor` base
 * units, each with its barcodes and optional prices. A pack without a price
 * sells at the single price times the factor, shown in grey.
 */
export function Packs({
    variantIndex,
    unit,
    packs,
    saved,
    shops,
    priceLevels,
    currencies,
    baseCurrency,
    canSeeCosts,
    errors,
    onChange,
}: {
    variantIndex: number;
    unit: string;
    packs: Pack[];
    saved: Map<string, SavedPackInfo>;
    shops: Shop[];
    priceLevels: { id: string; name: string }[];
    currencies: string[];
    baseCurrency: string;
    canSeeCosts: boolean;
    errors: Record<string, string | undefined>;
    onChange: (packs: Pack[]) => void;
}) {
    const { t } = useTrans();
    const prefix = `variants.${variantIndex}.packs`;

    const setPack = (index: number, patch: Partial<Pack>): void =>
        onChange(
            packs.map((pack, i) =>
                i === index ? { ...pack, ...patch } : pack,
            ),
        );

    return (
        <div className="space-y-3" data-test="packs">
            <div>
                <div className="text-sm font-medium">
                    {t('backoffice.products.packs')}
                </div>
                <p className="text-xs text-muted-foreground">
                    {t('backoffice.products.packs_hint')}
                </p>
                <InputError message={errors[prefix]} />
            </div>

            {packs.map((pack, i) => {
                const info = pack.id ? saved.get(pack.id) : undefined;
                const field = `${prefix}.${i}`;

                return (
                    <div
                        key={pack.id ?? `new-${i}`}
                        className="space-y-4 rounded-md border border-dashed p-4"
                        data-test="pack"
                    >
                        <div className="flex flex-wrap items-start gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor={`${field}-name`}>
                                    {t('backoffice.products.pack_name')}
                                </Label>
                                <Input
                                    icon={PackageOpen}
                                    id={`${field}-name`}
                                    className="w-48"
                                    maxLength={32}
                                    placeholder={t(
                                        'backoffice.products.pack_name_placeholder',
                                    )}
                                    value={pack.name}
                                    onChange={(e) =>
                                        setPack(i, { name: e.target.value })
                                    }
                                />
                                <InputError message={errors[`${field}.name`]} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor={`${field}-factor`}>
                                    {t('backoffice.products.pack_factor', {
                                        unit,
                                    })}
                                </Label>
                                <Input
                                    icon={Hash}
                                    id={`${field}-factor`}
                                    className="w-32"
                                    inputMode="decimal"
                                    placeholder="24"
                                    value={pack.factor}
                                    onChange={(e) =>
                                        setPack(i, { factor: e.target.value })
                                    }
                                />
                                <InputError
                                    message={errors[`${field}.factor`]}
                                />
                            </div>
                            <div className="grid gap-2 pt-7">
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id={`${field}-sold`}
                                        checked={pack.sold}
                                        onCheckedChange={(checked) =>
                                            setPack(i, {
                                                sold: checked === true,
                                            })
                                        }
                                    />
                                    <Label htmlFor={`${field}-sold`}>
                                        {t('backoffice.products.pack_sold')}
                                    </Label>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id={`${field}-bought`}
                                        checked={pack.bought}
                                        onCheckedChange={(checked) =>
                                            setPack(i, {
                                                bought: checked === true,
                                            })
                                        }
                                    />
                                    <Label htmlFor={`${field}-bought`}>
                                        {t('backoffice.products.pack_bought')}
                                    </Label>
                                </div>
                                <InputError message={errors[`${field}.sold`]} />
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="ml-auto"
                                aria-label={t(
                                    'backoffice.products.remove_pack',
                                )}
                                onClick={() =>
                                    onChange(packs.filter((_, j) => j !== i))
                                }
                            >
                                <Trash2 />
                            </Button>
                        </div>
                        <InputError message={errors[`${field}.id`]} />

                        <Barcodes
                            errorPrefix={`${field}.barcodes`}
                            barcodes={pack.barcodes}
                            errors={errors}
                            onChange={(barcodes) => setPack(i, { barcodes })}
                        />

                        <div className="space-y-2">
                            <div className="text-sm font-medium">
                                {t('backoffice.products.prices')}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {t('backoffice.products.pack_prices_hint', {
                                    factor: pack.factor || '…',
                                })}
                            </p>
                            <PriceGrid
                                idPrefix={`${field}-price`}
                                priceLevels={priceLevels}
                                currencies={currencies}
                                prices={pack.prices}
                                workedOut={info?.worked_out}
                                errors={errors}
                                errorPrefix={`${field}.prices`}
                                onChange={(levelId, currency, value) =>
                                    setPack(i, {
                                        prices: {
                                            ...pack.prices,
                                            [levelId]: {
                                                ...pack.prices[levelId],
                                                [currency]: value,
                                            },
                                        },
                                    })
                                }
                            />
                        </div>

                        <ShopPricesFields
                            idPrefix={`${field}-shop-price`}
                            shops={shops}
                            priceLevels={priceLevels}
                            currencies={currencies}
                            businessPrices={pack.prices}
                            value={pack.shop_prices}
                            errors={errors}
                            errorPrefix={`${field}.shop_prices`}
                            onChange={(shopPrices) =>
                                setPack(i, { shop_prices: shopPrices })
                            }
                        />

                        {canSeeCosts && info?.margin && (
                            <MarginNote
                                margin={info.margin}
                                currency={baseCurrency}
                                pack
                            />
                        )}
                    </div>
                );
            })}

            {packs.length < 10 && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => onChange([...packs, emptyPack()])}
                    data-test="add-pack"
                >
                    <Plus />
                    {t('backoffice.products.add_pack')}
                </Button>
            )}
        </div>
    );
}
