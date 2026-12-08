import { Plus, ScanBarcode, X } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';

/**
 * The barcodes of a variant or a pack (PRD-01, PRD-03): one input each,
 * with a button to add another. Errors are read under `errorPrefix`.
 * With `onLookup`, a barcode is looked up when the field is left or when a
 * scanner ends it with Enter, which then does not submit the form (MIG-01).
 */
export function Barcodes({
    errorPrefix,
    barcodes,
    errors,
    onChange,
    onLookup,
}: {
    errorPrefix: string;
    barcodes: string[];
    errors: Record<string, string | undefined>;
    onChange: (barcodes: string[]) => void;
    onLookup?: (barcode: string) => void;
}) {
    const { t } = useTrans();
    const shown = barcodes.length === 0 ? [''] : barcodes;

    return (
        <div className="grid gap-2">
            <Label>{t('backoffice.products.barcodes')}</Label>
            {shown.map((barcode, j) => (
                <div key={j} className="flex items-center gap-2">
                    <Input
                        icon={ScanBarcode}
                        aria-label={`${t('backoffice.products.barcodes')} ${j + 1}`}
                        className="w-64 font-mono"
                        maxLength={64}
                        placeholder={t(
                            'backoffice.products.barcode_placeholder',
                        )}
                        value={barcode}
                        onChange={(e) =>
                            onChange(
                                shown.map((value, k) =>
                                    k === j ? e.target.value.trim() : value,
                                ),
                            )
                        }
                        onBlur={() => barcode && onLookup?.(barcode)}
                        onKeyDown={(e) => {
                            if (onLookup && e.key === 'Enter') {
                                e.preventDefault();

                                if (barcode) {
                                    onLookup(barcode);
                                }
                            }
                        }}
                    />
                    {shown.length > 1 && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={t('backoffice.products.remove_barcode')}
                            onClick={() =>
                                onChange(shown.filter((_, k) => k !== j))
                            }
                        >
                            <X />
                        </Button>
                    )}
                    <InputError message={errors[`${errorPrefix}.${j}`]} />
                </div>
            ))}
            <div>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => onChange([...shown, ''])}
                >
                    <Plus />
                    {t('backoffice.products.add_barcode')}
                </Button>
            </div>
        </div>
    );
}
