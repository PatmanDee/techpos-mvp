import { Link } from '@inertiajs/react';
import { useTrans } from '@/hooks/use-trans';
import { barcode as barcodeRoute } from '@/routes/business/catalogue';
import productRoutes from '@/routes/business/products';

export type BarcodeLookup =
    | { status: 'taken'; product: { id: string; name: string } }
    | {
          status: 'found';
          name: string;
          category_id: string | null;
          category_name: string | null;
      }
    | { status: 'unknown' };

/** GS1 numbers only: other codes are a shop's own and never shared. */
const GS1 = /^(\d{8}|\d{12,14})$/;

/**
 * MIG-01, ADR 0023: asks the shared catalogue about a barcode. Null when it
 * is not a GS1 number or the request fails; the form then works as before,
 * which is also what happens offline.
 */
export async function lookUpBarcode(
    barcode: string,
): Promise<BarcodeLookup | null> {
    if (!GS1.test(barcode)) {
        return null;
    }

    try {
        const response = await fetch(barcodeRoute.url(barcode), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        return response.ok ? ((await response.json()) as BarcodeLookup) : null;
    } catch {
        return null;
    }
}

/**
 * What the catalogue said: the name it filled in, or the product that
 * already has the barcode.
 */
export function BarcodeLookupNote({ result }: { result: BarcodeLookup }) {
    const { t } = useTrans();

    if (result.status === 'taken') {
        return (
            <p
                className="text-sm text-amber-700 dark:text-amber-400"
                data-test="barcode-taken"
            >
                {t('backoffice.products.barcode_taken', {
                    name: result.product.name,
                })}{' '}
                <Link
                    href={productRoutes.edit(result.product.id)}
                    className="underline underline-offset-4"
                >
                    {t('backoffice.products.barcode_open')}
                </Link>
            </p>
        );
    }

    if (result.status === 'found') {
        return (
            <div
                className="space-y-1 text-sm text-muted-foreground"
                data-test="barcode-found"
            >
                <p>
                    {t('backoffice.products.barcode_found', {
                        name: result.name,
                    })}
                </p>
                {result.category_name && result.category_id === null && (
                    <p>
                        {t('backoffice.products.barcode_found_category', {
                            category: result.category_name,
                        })}
                    </p>
                )}
            </div>
        );
    }

    return null;
}
