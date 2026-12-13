import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import counts from '@/routes/business/stock/counts';

export type FoundItem = {
    variant_id: string;
    name: string;
    sku: string | null;
    unit: string;
    fractions: boolean;
    /** The SKU or a barcode equals what was typed: a scan. */
    exact: boolean;
};

/** Items are looked up from this many characters. */
const MIN_QUERY = 2;

/**
 * Finds items that keep stock by name, SKU or barcode. An older answer is
 * dropped. With onScan, pressing Enter on an exact SKU or barcode (what a
 * scanner sends) chooses it at once.
 */
export function ItemLookup({
    placeholder,
    onChoose,
    onScan,
    autoFocus = false,
}: {
    placeholder: string;
    onChoose: (item: FoundItem) => void;
    onScan?: (item: FoundItem) => void;
    autoFocus?: boolean;
}) {
    const { t } = useTrans();
    const [q, setQ] = useState('');
    const [found, setFound] = useState<FoundItem[]>([]);
    const [loading, setLoading] = useState(false);
    const term = q.trim();
    const ready = term.length >= MIN_QUERY;

    const search = (text: string, signal?: AbortSignal): Promise<FoundItem[]> =>
        fetch(counts.lookup.url({ query: { q: text } }), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal,
        })
            .then((response) => (response.ok ? response.json() : { items: [] }))
            .then((body: { items?: FoundItem[] }) => body.items ?? []);

    useEffect(() => {
        if (!ready) {
            setFound([]);
            setLoading(false);

            return;
        }

        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(() => {
            search(term, controller.signal)
                .then((items) => {
                    setFound(items);
                    setLoading(false);
                })
                .catch((error: unknown) => {
                    if (
                        !(
                            error instanceof DOMException &&
                            error.name === 'AbortError'
                        )
                    ) {
                        setFound([]);
                        setLoading(false);
                    }
                });
        }, 200);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [ready, term]);

    const enter = (): void => {
        if (onScan === undefined || term === '') {
            return;
        }

        // A scanner types fast and presses Enter: ask straight away.
        search(term)
            .then((items) => {
                const exact = items.filter((item) => item.exact);

                if (exact.length === 1) {
                    onScan(exact[0]);
                    setQ('');
                }
            })
            .catch(() => undefined);
    };

    return (
        <div className="space-y-2">
            <Input
                icon={Search}
                type="search"
                className="sm:max-w-md"
                placeholder={placeholder}
                aria-label={placeholder}
                value={q}
                autoFocus={autoFocus}
                onChange={(e) => setQ(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        enter();
                    }
                }}
                data-test="count-find"
            />
            {ready && (
                <div
                    className="overflow-hidden rounded-md border sm:max-w-md"
                    aria-live="polite"
                >
                    {loading ? (
                        <p className="flex items-center gap-2 px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            <Spinner />
                            {t('backoffice.counts.create.searching')}
                        </p>
                    ) : found.length === 0 ? (
                        <p className="px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            {t('backoffice.counts.create.nothing_found', {
                                q: term,
                            })}
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {found.map((item) => (
                                <li key={item.variant_id}>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onChoose(item);
                                            setQ('');
                                        }}
                                        className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left transition-colors hover:bg-muted/60"
                                        data-test="found-item"
                                    >
                                        <span className="min-w-0">
                                            <span className="block truncate font-medium">
                                                {item.name}
                                            </span>
                                            <span className="block font-mono text-[0.8125rem] text-muted-foreground">
                                                {item.sku}
                                            </span>
                                        </span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
