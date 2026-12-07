import { Plus, X } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';

/**
 * The barcodes of a variant or a pack (PRD-01, PRD-03): one input each,
 * with a button to add another. Errors are read under `errorPrefix`.
 */
export function Barcodes({
    errorPrefix,
    barcodes,
    errors,
    onChange,
}: {
    errorPrefix: string;
    barcodes: string[];
    errors: Record<string, string | undefined>;
    onChange: (barcodes: string[]) => void;
}) {
    const { t } = useTrans();
    const shown = barcodes.length === 0 ? [''] : barcodes;

    return (
        <div className="grid gap-2">
            <Label>{t('backoffice.products.barcodes')}</Label>
            {shown.map((barcode, j) => (
                <div key={j} className="flex items-center gap-2">
                    <Input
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
