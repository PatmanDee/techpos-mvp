import { router, usePage } from '@inertiajs/react';
import { CornerDownLeft, FileText, Search } from 'lucide-react';
import type { KeyboardEvent } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Thumb } from '@/components/data-table';
import { Badge } from '@/components/ui/badge';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useBusinessNavigation } from '@/hooks/use-business-navigation';
import { useConsoleNavigation } from '@/hooks/use-console-navigation';
import { useTrans } from '@/hooks/use-trans';
import { cn, toUrl } from '@/lib/utils';
import { search as searchRoute } from '@/routes/business';
import type { NavItem } from '@/types';

type FoundProduct = {
    id: string;
    name: string;
    sku: string | null;
    archived: boolean;
    thumb_url: string | null;
    url: string;
};

type Result =
    | { kind: 'page'; key: string; page: NavItem; href: string }
    | { kind: 'product'; key: string; product: FoundProduct; href: string };

/** Products are looked up from this many characters. */
const MIN_PRODUCT_QUERY = 2;

/** Mac keyboards say ⌘ where others say Ctrl. */
const isMac =
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad/.test(navigator.userAgent);

/**
 * ADR 0024: the navbar search, opened by its button or Ctrl+/ (⌘/ on a
 * Mac). Pages come from the navigation the person may open; products come
 * from the server by name, SKU or barcode. Arrow keys move, Enter opens.
 */
export function NavbarSearch() {
    const { t } = useTrans();
    const { auth } = usePage().props;
    const [open, setOpen] = useState(false);

    useEffect(() => {
        const onKey = (event: globalThis.KeyboardEvent): void => {
            if ((event.ctrlKey || event.metaKey) && event.key === '/') {
                event.preventDefault();
                setOpen((was) => !was);
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="flex h-9 items-center gap-2 rounded-md px-2 text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                aria-label={t('backoffice.navbar.search')}
                aria-keyshortcuts={isMac ? 'Meta+/' : 'Control+/'}
                data-test="navbar-search"
            >
                <Search className="size-5" />
                <span className="hidden text-[0.9375rem] sm:inline">
                    {t('backoffice.navbar.search')}
                </span>
                <kbd className="hidden rounded border bg-muted px-1.5 py-0.5 font-sans text-[0.6875rem] font-medium sm:inline">
                    {isMac ? '⌘ /' : 'Ctrl /'}
                </kbd>
            </button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent
                    className="top-[12%] translate-y-0 gap-0 overflow-hidden p-0 sm:max-w-xl sm:p-0"
                    showCloseButton={false}
                >
                    <DialogTitle className="sr-only">
                        {t('backoffice.navbar.search')}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {t('backoffice.navbar.search_hint')}
                    </DialogDescription>
                    {open && (
                        <SearchPanel
                            withProducts={auth.business !== null}
                            onDone={() => setOpen(false)}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

function SearchPanel({
    withProducts,
    onDone,
}: {
    withProducts: boolean;
    onDone: () => void;
}) {
    const { t } = useTrans();
    const navigation = useBusinessNavigation();
    const console = useConsoleNavigation();
    const [q, setQ] = useState('');
    const [products, setProducts] = useState<FoundProduct[]>([]);
    const [loading, setLoading] = useState(false);
    const [active, setActive] = useState(0);
    const list = useRef<HTMLUListElement>(null);

    const pages = useMemo(() => {
        const all = [
            ...navigation.main,
            ...navigation.sales,
            ...navigation.products,
            ...navigation.stock,
            ...navigation.insights,
            ...navigation.staff,
            ...navigation.shops,
            ...navigation.settings,
            ...console,
        ];
        const seen = new Set<string>();

        return all.filter((page) => {
            const href = toUrl(page.href);

            if (seen.has(href)) {
                return false;
            }

            seen.add(href);

            return true;
        });
    }, [navigation, console]);

    const term = q.trim().toLowerCase();
    const matchedPages = pages
        .filter((page) => page.title.toLowerCase().includes(term))
        .slice(0, term === '' ? 6 : 8);

    // Products: asked for after a short pause; an older answer is dropped.
    useEffect(() => {
        if (!withProducts || term.length < MIN_PRODUCT_QUERY) {
            setProducts([]);
            setLoading(false);

            return;
        }

        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(() => {
            fetch(searchRoute.url({ query: { q: term } }), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((response) =>
                    response.ok ? response.json() : { products: [] },
                )
                .then((body: { products?: FoundProduct[] }) => {
                    setProducts(body.products ?? []);
                    setLoading(false);
                })
                .catch((error: unknown) => {
                    if (
                        !(
                            error instanceof DOMException &&
                            error.name === 'AbortError'
                        )
                    ) {
                        setProducts([]);
                        setLoading(false);
                    }
                });
        }, 200);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [term, withProducts]);

    const results: Result[] = [
        ...matchedPages.map((page): Result => ({
            kind: 'page',
            key: `page-${toUrl(page.href)}`,
            page,
            href: toUrl(page.href),
        })),
        ...products.map((product): Result => ({
            kind: 'product',
            key: `product-${product.id}`,
            product,
            href: product.url,
        })),
    ];
    const current = Math.min(active, Math.max(results.length - 1, 0));

    const go = (result: Result): void => {
        onDone();
        router.visit(result.href);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>): void => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();

            if (results.length === 0) {
                return;
            }

            const next =
                (current +
                    (event.key === 'ArrowDown' ? 1 : -1) +
                    results.length) %
                results.length;
            setActive(next);
            list.current
                ?.querySelector(`[data-index="${next}"]`)
                ?.scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && results[current]) {
            event.preventDefault();
            go(results[current]);
        }
    };

    const optionId = (index: number): string => `search-option-${index}`;
    let index = -1;

    return (
        <div>
            <div className="flex items-center gap-3 border-b px-4">
                <Search className="size-5 shrink-0 text-muted-foreground" />
                <input
                    autoFocus
                    type="text"
                    role="combobox"
                    aria-expanded={results.length > 0}
                    aria-controls="search-results"
                    aria-activedescendant={
                        results.length > 0 ? optionId(current) : undefined
                    }
                    aria-label={t('backoffice.navbar.search')}
                    placeholder={t('backoffice.navbar.search_placeholder')}
                    className="h-14 w-full bg-transparent text-[0.9375rem] outline-none placeholder:text-muted-foreground"
                    value={q}
                    onChange={(event) => {
                        setQ(event.target.value);
                        setActive(0);
                    }}
                    onKeyDown={onKeyDown}
                    data-test="search-input"
                />
                {loading && <Spinner className="text-muted-foreground" />}
                <kbd className="rounded border bg-muted px-1.5 py-0.5 text-[0.6875rem] font-medium text-muted-foreground">
                    Esc
                </kbd>
            </div>

            <ul
                ref={list}
                id="search-results"
                role="listbox"
                aria-label={t('backoffice.navbar.search')}
                className="max-h-[60vh] overflow-y-auto p-2"
            >
                {matchedPages.length > 0 && (
                    <GroupHeading>{t('backoffice.navbar.pages')}</GroupHeading>
                )}
                {matchedPages.map((page) => {
                    index++;
                    const i = index;
                    const Icon = page.icon ?? FileText;

                    return (
                        <Option
                            key={`page-${toUrl(page.href)}`}
                            id={optionId(i)}
                            index={i}
                            active={i === current}
                            onHover={() => setActive(i)}
                            onChoose={() => go(results[i])}
                        >
                            <span className="flex size-[2.375rem] shrink-0 items-center justify-center rounded-md bg-primary/16 text-primary">
                                <Icon className="size-5" />
                            </span>
                            <span className="flex-1 truncate">
                                {page.title}
                            </span>
                        </Option>
                    );
                })}

                {products.length > 0 && (
                    <GroupHeading>
                        {t('backoffice.navbar.products')}
                    </GroupHeading>
                )}
                {products.map((product) => {
                    index++;
                    const i = index;

                    return (
                        <Option
                            key={product.id}
                            id={optionId(i)}
                            index={i}
                            active={i === current}
                            onHover={() => setActive(i)}
                            onChoose={() => go(results[i])}
                        >
                            <Thumb
                                src={product.thumb_url}
                                id={product.id}
                                name={product.name}
                            />
                            <span className="min-w-0 flex-1">
                                <span className="block truncate">
                                    {product.name}
                                </span>
                                {product.sku && (
                                    <span className="block font-mono text-[0.8125rem] text-muted-foreground">
                                        {product.sku}
                                    </span>
                                )}
                            </span>
                            {product.archived && (
                                <Badge variant="secondary">
                                    {t('backoffice.products.archived')}
                                </Badge>
                            )}
                        </Option>
                    );
                })}

                {results.length === 0 && !loading && (
                    <li className="px-3 py-10 text-center text-[0.9375rem] text-muted-foreground">
                        {term === ''
                            ? t('backoffice.navbar.search_hint')
                            : t('backoffice.navbar.no_results', {
                                  q: q.trim(),
                              })}
                    </li>
                )}
            </ul>
        </div>
    );
}

function GroupHeading({ children }: { children: string }) {
    return (
        <li
            role="presentation"
            className="px-3 pt-3 pb-1 text-[0.8125rem] font-medium tracking-wide text-muted-foreground uppercase"
        >
            {children}
        </li>
    );
}

function Option({
    id,
    index,
    active,
    onHover,
    onChoose,
    children,
}: {
    id: string;
    index: number;
    active: boolean;
    onHover: () => void;
    onChoose: () => void;
    children: React.ReactNode;
}) {
    return (
        <li
            id={id}
            role="option"
            aria-selected={active}
            data-index={index}
            onMouseMove={onHover}
            onClick={onChoose}
            className={cn(
                'flex cursor-pointer items-center gap-3 rounded-md px-3 py-2 text-[0.9375rem]',
                active && 'bg-primary/10 text-primary',
            )}
        >
            {children}
            {active && (
                <CornerDownLeft
                    aria-hidden="true"
                    className="size-4 shrink-0 text-muted-foreground"
                />
            )}
        </li>
    );
}
