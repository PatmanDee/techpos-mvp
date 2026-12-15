import { format, type Money } from '@pos/core';
import { FlashList } from '@shopify/flash-list';
import { router, useFocusEffect } from 'expo-router';
import { ClipboardList, ScanBarcode, Search, X } from 'lucide-react-native';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    Keyboard,
    Modal,
    Pressable,
    ScrollView,
    StyleSheet,
    TextInput,
    type TextInputInstance,
    View,
    useWindowDimensions,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { parseAmount } from '../../amount';
import { useApp, useSession } from '../../app-state';
import { lineKey, type CartLine } from '../../cart/cart';
import { useCart } from '../../cart/CartProvider';
import {
    scanHits,
    searchVariants,
    useCatalogue,
    useFavourites,
    useSearchIndex,
    type Product,
    type Variant,
} from '../../catalogue/catalogue';
import { priceOf } from '../../catalogue/prices';
import { useThumbnails } from '../../catalogue/thumbnails';
import { looksLikeBarcode } from '../../catalogue/search';
import { AmountSheet } from '../../components/AmountSheet';
import { ApprovalStep } from '../../components/ApprovalStep';
import { CartDiscountSheet } from '../../components/CartDiscountSheet';
import {
    CameraScanner,
    type ScanFeedback,
} from '../../components/CameraScanner';
import { CartBar, CartList } from '../../components/CartList';
import { CustomerSheet } from '../../components/CustomerSheet';
import { useCustomersOn } from '../../customers/useCustomers';
import { ExchangeBanner } from '../../components/ExchangeBanner';
import { SaveTicketSheet } from '../../components/SaveTicketSheet';
import { ShiftBanner } from '../../components/ShiftBanner';
import { SplitTicketSheet } from '../../components/SplitTicketSheet';
import { TicketBanner } from '../../components/TicketBanner';
import { TicketsSheet } from '../../components/TicketsSheet';
import { useExchange } from '../../exchange/ExchangeProvider';
import {
    useAddTicket,
    useLoadTicket,
    type TicketNotice,
} from '../../tickets/useLoadTicket';
import { useTickets } from '../../tickets/useTickets';
import { ShortageSheet } from '../../components/ShortageSheet';
import { stockCheck } from '../../stock/shortages';
import { useStock } from '../../stock/StockProvider';
import { useShortages } from '../../stock/useShortages';
import { LineSheet, type PackOption } from '../../components/LineSheet';
import { Sheet } from '../../components/Sheet';
import { ProductTile, type TileModel } from '../../components/ProductTile';
import { ScanChoiceSheet, optionName } from '../../components/ScanChoiceSheet';
import { ScannerInput } from '../../components/ScannerInput';
import { t } from '../../i18n';
import { cartPaneWidth, tileColumns } from '../../layout';
import {
    fonts,
    fontSizes,
    radius,
    sizes,
    spacing,
    useTheme,
} from '../../theme';
import { cleanScan, resolveScan, type ScanOption } from '../../scan/resolve';
import { mayApprove, needsApproval } from '../../till/rights';
import { useSync } from '../../sync/SyncProvider';
import { useTill } from '../../till/TillProvider';
import {
    Button,
    Card,
    Chip,
    ErrorText,
    Field,
    IconButton,
    Text,
} from '../../ui';

/**
 * POS-01 to POS-06, POS-10, POS-12 (ADR 0025 section 6): search by name,
 * SKU or barcode from the local database, category chips starting with
 * Favourites, product tiles with the price this till charges at the cart's
 * price level, a "+ Amount" tile, and the cart as a bar on phones or a pane
 * from 600 dp. Long-press a tile, or tap a cart line, for the line sheet.
 */
type Filter =
    | { kind: 'favourites' }
    | { kind: 'all' }
    | { kind: 'category'; id: string };

/** The "+ Amount" tile's id; no variant has it. */
const AMOUNT_TILE = '+amount';

type LineSheetState = { index: number } | { line: CartLine } | null;

export default function Sell() {
    const { db, touch, session: appSession } = useApp();
    const { connected } = useSync();
    const session = useSession();
    const { c } = useTheme();
    const { width } = useWindowDimensions();
    const insets = useSafeAreaInsets();
    const { pricing, terms, taxFor, levels, rights, approvers } = useTill();
    const cart = useCart();
    const catalogue = useCatalogue(db);
    const searchMode = useSearchIndex(db, catalogue);
    const favourites = useFavourites(db, session.device.id);
    const thumbnails = useThumbnails(db, appSession, connected);

    const [query, setQuery] = useState('');
    const [found, setFound] = useState<string[] | null>(null);
    const [filter, setFilter] = useState<Filter>({ kind: 'favourites' });
    const [choosing, setChoosing] = useState<Product | null>(null);
    const [openItem, setOpenItem] = useState<{
        product: Product;
        variant: Variant;
    } | null>(null);
    /** A scan the till could not sell; `search` offers the code to search. */
    const [notice, setNotice] = useState<{
        text: string;
        search: string | null;
    } | null>(null);
    const [cameraOpen, setCameraOpen] = useState(false);
    const [scanChoice, setScanChoice] = useState<{
        code: string;
        options: ScanOption[];
    } | null>(null);
    const [searchFocused, setSearchFocused] = useState(false);
    const [screenFocused, setScreenFocused] = useState(true);
    const searchRef = useRef<TextInputInstance>(null);
    const [cartOpen, setCartOpen] = useState(false);
    const [detail, setDetail] = useState(false);
    const [lineSheet, setLineSheet] = useState<LineSheetState>(null);
    const [amountOpen, setAmountOpen] = useState(false);
    const [discountOpen, setDiscountOpen] = useState(false);
    const [levelToApprove, setLevelToApprove] = useState<string | null>(null);
    // ADR 0030: open tickets (TKT-01 to TKT-03), behind TillOpenTickets.
    const tickets = useTickets();
    const { exchange } = useExchange();
    const [ticketsOpen, setTicketsOpen] = useState(false);
    const [saveTicketOpen, setSaveTicketOpen] = useState(false);
    // TKT-02, ADR 0030 part 6b: splitting, behind TillTicketMerge.
    const [splitOpen, setSplitOpen] = useState(false);
    // ADR 0031: customers (CUS-01 to CUS-04), behind TillCustomers.
    const customersOn = useCustomersOn();
    const [customerOpen, setCustomerOpen] = useState(false);
    const [ticketNotice, setTicketNotice] = useState<{
        text: string;
        ticket: TicketNotice | null;
    } | null>(null);
    const levelPricing = useMemo(
        () => ({ ...pricing, level: cart.level }),
        [pricing, cart.level],
    );

    const pane = cartPaneWidth(width);
    const gridWidth = width - pane - (width >= 840 ? sizes.rail : 0);
    const columns = tileColumns(gridWidth - 2 * spacing.sm);

    // Search as the cashier types: well under a second from SQLite FTS.
    useEffect(() => {
        if (searchMode === null || query.trim() === '') {
            setFound(null);

            return;
        }

        let current = true;
        const timer = setTimeout(() => {
            void searchVariants(db, searchMode, query).then((ids) => {
                if (current) {
                    setFound(ids);
                }
            });
        }, 120);

        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [db, searchMode, query]);

    const priceFor = useCallback(
        (variant: Variant, packId: string | null = null): Money | null => {
            const pack = packId === null ? null : catalogue.packs.get(packId);

            return (
                priceOf(
                    levelPricing,
                    variant.id,
                    pack === undefined || pack === null
                        ? null
                        : { id: pack.id, factor: pack.factor },
                    terms.currency,
                )?.price ?? null
            );
        },
        [levelPricing, catalogue.packs, terms.currency],
    );

    // POS-12: a cart line's price at another level, by the same tillPrice.
    const priceAtLevel = useCallback(
        (line: CartLine, level: string): Money | null => {
            const pack =
                line.packId === null
                    ? undefined
                    : catalogue.packs.get(line.packId);

            return line.variantId === null
                ? null
                : (priceOf(
                      { ...pricing, level },
                      line.variantId,
                      pack === undefined
                          ? null
                          : { id: pack.id, factor: pack.factor },
                      terms.currency,
                  )?.price ?? null);
        },
        [pricing, catalogue.packs, terms.currency],
    );

    // ADR 0030: a reopened ticket's items take today's VAT rate.
    const taxOfLine = useCallback(
        (line: CartLine) => {
            const variant =
                line.variantId === null
                    ? undefined
                    : catalogue.variants.get(line.variantId);
            const product =
                variant === undefined
                    ? undefined
                    : catalogue.byId.get(variant.productId);

            return product === undefined ? null : taxFor(product.taxCategory);
        },
        [catalogue.variants, catalogue.byId, taxFor],
    );
    const loadTicket = useLoadTicket(priceAtLevel, taxOfLine);
    const addTicket = useAddTicket(priceAtLevel, taxOfLine);
    const mayTicket = tickets.on && exchange === null;
    const mayMerge = mayTicket && tickets.merge;

    /**
     * CUS-04: taking the customer off goes back to Retail, unless the
     * cashier may choose a level themselves.
     */
    const removeCustomer = (): void => {
        cart.removeCustomer(
            !needsApproval(rights, { priceLevel: true }),
            priceAtLevel,
        );
    };

    const changeLevel = (level: string): void => {
        if (needsApproval(rights, { priceLevel: level !== 'retail' })) {
            setLevelToApprove(level);
        } else {
            cart.setLevel(level, null, priceAtLevel);
        }
    };

    /** The line a tile would add, before it is added. */
    const lineFor = useCallback(
        (
            product: Product,
            variant: Variant,
            packId: string | null = null,
            typed: Money | null = null,
        ): CartLine | null => {
            const tax = taxFor(product.taxCategory);
            const price = typed ?? priceFor(variant, packId);

            if (tax === null || price === null) {
                return null;
            }

            const pack =
                packId === null ? undefined : catalogue.packs.get(packId);
            const baseName = [product.name, variant.name]
                .filter(Boolean)
                .join(' · ');

            return {
                key: lineKey(variant.id, packId),
                variantId: variant.id,
                packId,
                name: [baseName, pack?.name].filter(Boolean).join(' · '),
                baseName,
                unit: variant.unit,
                unitPrice: price,
                quantity: '1',
                taxCategory: tax,
                kind: 'item',
                ...(typed === null ? {} : { typedPrice: true }),
            };
        },
        [catalogue.packs, priceFor, taxFor],
    );

    const addVariant = useCallback(
        (
            product: Product,
            variant: Variant,
            packId: string | null = null,
            typed: Money | null = null,
        ) => {
            const line = lineFor(product, variant, packId, typed);

            if (line !== null) {
                cart.add(line);
            }
        },
        [cart, lineFor],
    );

    const pick = useCallback(
        (product: Product, variant: Variant, sheet = false) => {
            if (variant.openPrice) {
                setOpenItem({ product, variant });
            } else if (sheet) {
                const line = lineFor(product, variant);

                if (line !== null) {
                    setLineSheet({ line });
                }
            } else {
                addVariant(product, variant);
            }
        },
        [addVariant, lineFor],
    );

    const packsFor = (line: CartLine): PackOption[] => {
        const variant =
            line.variantId === null
                ? undefined
                : catalogue.variants.get(line.variantId);

        return variant === undefined
            ? []
            : [...catalogue.packs.values()]
                  .filter((p) => p.variantId === variant.id)
                  .map((p) => ({
                      id: p.id,
                      name: p.name,
                      price: priceFor(variant, p.id),
                  }));
    };

    // Tiles: one per product (variants share the product's tile and are
    // chosen after the tap), or one per variant in search results.
    const tiles = useMemo((): {
        tile: TileModel;
        product: Product;
        variant: Variant | null;
    }[] => {
        const forVariant = (
            product: Product,
            variant: Variant,
            own: boolean,
        ) => {
            const price = priceFor(variant);
            const sellable =
                taxFor(product.taxCategory) !== null &&
                (variant.openPrice || price !== null);

            return {
                product,
                variant: own || product.variants.length === 1 ? variant : null,
                tile: {
                    id: own ? variant.id : product.id,
                    name:
                        own && variant.name !== null
                            ? `${product.name} · ${variant.name}`
                            : product.name,
                    price: variant.openPrice
                        ? t('sell.typedPrice')
                        : price === null
                          ? t('sell.notSold', { currency: terms.currency })
                          : format(price),
                    colour: product.tileColour,
                    round: product.tileShape === 'round',
                    disabled: !sellable,
                    image: thumbnails.get(product.id) ?? null,
                },
            };
        };

        if (found !== null) {
            return found.flatMap((id) => {
                const variant = catalogue.variants.get(id);
                const product =
                    variant === undefined
                        ? undefined
                        : catalogue.byId.get(variant.productId);

                return variant === undefined || product === undefined
                    ? []
                    : [
                          forVariant(
                              product,
                              variant,
                              product.variants.length > 1,
                          ),
                      ];
            });
        }

        let products = catalogue.products;

        if (filter.kind === 'category') {
            products = products.filter((p) => p.categoryId === filter.id);
        } else if (filter.kind === 'favourites' && favourites.length > 0) {
            const ids = new Set(
                favourites.flatMap(
                    (id) => catalogue.variants.get(id)?.productId ?? [],
                ),
            );
            products = products.filter((p) => ids.has(p.id));
        }

        const amountTile = {
            product: { id: AMOUNT_TILE } as Product,
            variant: null,
            tile: {
                id: AMOUNT_TILE,
                name: t('sell.customAmount'),
                price: t('sell.customAmountHint'),
                colour: null,
                round: false,
                disabled: taxFor('standard') === null,
                image: null,
            },
        };

        return [
            ...products.flatMap((p) =>
                p.variants[0] === undefined
                    ? []
                    : [forVariant(p, p.variants[0], false)],
            ),
            amountTile,
        ];
    }, [
        found,
        filter,
        favourites,
        catalogue,
        priceFor,
        taxFor,
        terms.currency,
        thumbnails,
    ]);

    const onTile = useCallback(
        (id: string, sheet = false) => {
            if (id === AMOUNT_TILE) {
                setAmountOpen(true);

                return;
            }

            const entry = tiles.find((x) => x.tile.id === id);

            if (entry === undefined) {
                return;
            }

            if (entry.variant !== null) {
                pick(entry.product, entry.variant, sheet);
            } else {
                setDetail(sheet);
                setChoosing(entry.product);
            }
        },
        [tiles, pick],
    );
    const onTileLong = useCallback((id: string) => onTile(id, true), [onTile]);

    // POS-02 (slice 7): one path for every way a code arrives: a scanner
    // typing into the hidden input, the camera, or the search box.
    const handleScan = useCallback(
        async (raw: string): Promise<ScanFeedback> => {
            touch();
            const code = cleanScan(raw) ?? '';
            const result = resolveScan(
                code,
                code === ''
                    ? { barcodes: [], skus: [] }
                    : await scanHits(db, code),
                catalogue,
            );

            switch (result.kind) {
                case 'add': {
                    const line = lineFor(
                        result.product,
                        result.variant,
                        result.packId,
                    );

                    if (line === null) {
                        return {
                            ok: false,
                            text: t('scan.cannotSell', {
                                name: optionName(result, catalogue),
                                currency: terms.currency,
                            }),
                        };
                    }

                    cart.add(line);

                    return {
                        ok: true,
                        text: t('camera.added', { name: line.name }),
                    };
                }
                case 'price':
                    setOpenItem({
                        product: result.product,
                        variant: result.variant,
                    });

                    return { close: true };
                case 'choose':
                    setScanChoice({
                        code: result.code,
                        options: result.options,
                    });

                    return { close: true };
                case 'notForSale':
                    return {
                        ok: false,
                        text: t('scan.notForSale', { code: result.code }),
                    };
                case 'unknown':
                    return {
                        ok: false,
                        text: t('scan.unknown', { code: result.code }),
                    };
            }
        },
        [db, catalogue, lineFor, cart, terms.currency, touch],
    );

    /** A hardware scan, or Enter in the search box: problems show above the tiles. */
    const scanToCart = useCallback(
        async (raw: string, quiet: boolean): Promise<void> => {
            const feedback = await handleScan(raw);

            if ('close' in feedback || feedback.ok) {
                setQuery('');
                setNotice(null);
            } else if (!quiet) {
                const code = cleanScan(raw);
                setNotice({
                    text: feedback.text,
                    search:
                        code !== null && feedback.text.includes(code)
                            ? code
                            : null,
                });
            }
        },
        [handleScan],
    );

    // A whole barcode typed or scanned into the search box adds the item
    // straight away; anything else stays a search.
    useEffect(() => {
        if (query.trim().length >= 8 && looksLikeBarcode(query)) {
            void scanToCart(query, true);
        }
    }, [query, scanToCart]);

    useFocusEffect(
        useCallback(() => {
            setScreenFocused(true);

            return () => setScreenFocused(false);
        }, []),
    );

    // The search box gives focus back to the scanner when its keyboard goes.
    useEffect(() => {
        const sub = Keyboard.addListener('keyboardDidHide', () =>
            searchRef.current?.blur(),
        );

        return () => sub.remove();
    }, []);

    // POS-09: the owner's setting decides whether a short item warns or
    // blocks before Charge (ADR 0027 part 8).
    const stock = useStock();
    const short = useShortages();
    const [shortOpen, setShortOpen] = useState(false);
    const check = stockCheck(stock.mode, short, stock.ready);

    const scannerActive =
        screenFocused &&
        !searchFocused &&
        !cartOpen &&
        !cameraOpen &&
        !amountOpen &&
        !discountOpen &&
        choosing === null &&
        openItem === null &&
        lineSheet === null &&
        levelToApprove === null &&
        scanChoice === null &&
        !shortOpen &&
        !ticketsOpen &&
        !saveTicketOpen &&
        !splitOpen;

    const pay = (): void => {
        setShortOpen(false);
        setCartOpen(false);
        router.push('/pay');
    };

    const charge = (): void => {
        if (check === 'go') {
            pay();

            return;
        }

        setCartOpen(false);
        setShortOpen(true);
    };

    const chips: { key: string; label: string; filter: Filter }[] = [
        {
            key: 'fav',
            label: t('sell.favourites'),
            filter: { kind: 'favourites' },
        },
        { key: 'all', label: t('sell.all'), filter: { kind: 'all' } },
        ...catalogue.categories.map((cat) => ({
            key: cat.id,
            label: cat.name,
            filter: { kind: 'category', id: cat.id } as Filter,
        })),
    ];
    const isSelected = (f: Filter) =>
        found === null &&
        f.kind === filter.kind &&
        (f.kind !== 'category' ||
            (filter.kind === 'category' && filter.id === f.id));

    return (
        <View style={styles.screen}>
            <View style={styles.main}>
                <ExchangeBanner />
                <ShiftBanner />
                {ticketNotice !== null && (
                    <TicketBanner
                        notice={ticketNotice}
                        onClose={() => setTicketNotice(null)}
                        onUseOther={() => {
                            const other = ticketNotice.ticket;

                            if (other?.other == null) {
                                return;
                            }

                            const result = loadTicket(other.state, other.other);

                            setTicketNotice(
                                'notice' in result
                                    ? {
                                          text: t('tickets.opened', {
                                              ticket: result.notice.title,
                                          }),
                                          ticket: result.notice,
                                      }
                                    : {
                                          text:
                                              result.problem === 'currency'
                                                  ? t('tickets.currency', {
                                                        currency:
                                                            result.currency,
                                                    })
                                                  : t('tickets.broken'),
                                          ticket: null,
                                      },
                            );
                        }}
                    />
                )}
                <View
                    style={[
                        styles.search,
                        { backgroundColor: c.card, borderColor: c.input },
                    ]}
                >
                    <Search color={c.mutedForeground} size={20} />
                    <TextInput
                        ref={searchRef}
                        value={query}
                        onChangeText={(text) => {
                            setQuery(text);
                            setNotice(null);
                        }}
                        onFocus={() => setSearchFocused(true)}
                        onBlur={() => setSearchFocused(false)}
                        onSubmitEditing={() =>
                            void scanToCart(query, !looksLikeBarcode(query))
                        }
                        placeholder={t('sell.search')}
                        placeholderTextColor={c.mutedForeground}
                        returnKeyType="search"
                        autoCorrect={false}
                        autoCapitalize="none"
                        maxFontSizeMultiplier={1.3}
                        style={[styles.searchInput, { color: c.foreground }]}
                    />
                    {query !== '' && (
                        <IconButton
                            label={t('common.close')}
                            onPress={() => setQuery('')}
                        >
                            <X color={c.mutedForeground} size={18} />
                        </IconButton>
                    )}
                    <IconButton
                        label={t('sell.scan')}
                        onPress={() => {
                            setNotice(null);
                            setCameraOpen(true);
                        }}
                    >
                        <ScanBarcode color={c.primary} size={22} />
                    </IconButton>
                    {mayTicket && (
                        <IconButton
                            label={
                                tickets.open === 0
                                    ? t('tickets.button')
                                    : t('tickets.buttonCount', {
                                          count: tickets.open,
                                      })
                            }
                            onPress={() => setTicketsOpen(true)}
                        >
                            <ClipboardList color={c.primary} size={22} />
                            {tickets.open > 0 && (
                                <View
                                    style={[
                                        styles.count,
                                        { backgroundColor: c.primary },
                                    ]}
                                >
                                    <Text
                                        variant="small"
                                        color={c.primaryForeground}
                                    >
                                        {tickets.open > 99
                                            ? '99+'
                                            : String(tickets.open)}
                                    </Text>
                                </View>
                            )}
                        </IconButton>
                    )}
                </View>
                <ScannerInput
                    active={scannerActive}
                    onCode={(code) => void scanToCart(code, false)}
                />

                {found === null && (
                    <ScrollView
                        horizontal
                        showsHorizontalScrollIndicator={false}
                        contentContainerStyle={styles.chips}
                        style={styles.chipRow}
                    >
                        {chips.map((chip) => (
                            <Chip
                                key={chip.key}
                                label={chip.label}
                                selected={isSelected(chip.filter)}
                                onPress={() => setFilter(chip.filter)}
                            />
                        ))}
                    </ScrollView>
                )}

                {notice !== null && (
                    <View style={styles.notice}>
                        <ErrorText message={notice.text} />
                        {notice.search !== null && (
                            <Button
                                kind="text"
                                label={t('scan.searchInstead')}
                                onPress={() => {
                                    setQuery(notice.search ?? '');
                                    setNotice(null);
                                    searchRef.current?.focus();
                                }}
                            />
                        )}
                    </View>
                )}

                {found === null &&
                    filter.kind === 'category' &&
                    (catalogue.itemsIn.get(filter.id) ?? 0) === 0 && (
                        <Text variant="muted" style={styles.emptyCategory}>
                            {t('sell.emptyCategory', {
                                category:
                                    catalogue.categories.find(
                                        (cat) => cat.id === filter.id,
                                    )?.name ?? '',
                            })}
                        </Text>
                    )}

                {tiles.length === 0 ? (
                    <View style={styles.empty}>
                        <Text variant="muted" style={styles.emptyText}>
                            {found !== null
                                ? t('sell.noResults', { query })
                                : t('sell.emptyCatalogue')}
                        </Text>
                    </View>
                ) : (
                    <FlashList
                        key={columns}
                        data={tiles}
                        numColumns={columns}
                        keyExtractor={(x) => x.tile.id}
                        keyboardShouldPersistTaps="handled"
                        contentContainerStyle={styles.grid}
                        renderItem={({ item }) => (
                            <ProductTile
                                tile={item.tile}
                                onPress={onTile}
                                onLongPress={onTileLong}
                            />
                        )}
                    />
                )}

                {pane === 0 && (
                    <CartBar
                        onOpen={() => setCartOpen(true)}
                        onCharge={charge}
                    />
                )}
            </View>

            {pane > 0 && (
                <View
                    style={[
                        styles.pane,
                        {
                            width: pane,
                            backgroundColor: c.card,
                            borderColor: c.border,
                        },
                    ]}
                >
                    <CartList
                        onCharge={charge}
                        onOpenLine={(index) => setLineSheet({ index })}
                        onCartDiscount={() => setDiscountOpen(true)}
                        onLevel={changeLevel}
                        {...(customersOn
                            ? { onCustomer: () => setCustomerOpen(true) }
                            : {})}
                        {...(mayTicket
                            ? { onSaveTicket: () => setSaveTicketOpen(true) }
                            : {})}
                        {...(mayMerge
                            ? { onSplit: () => setSplitOpen(true) }
                            : {})}
                    />
                </View>
            )}

            <Modal
                visible={pane === 0 && cartOpen}
                animationType="slide"
                onRequestClose={() => setCartOpen(false)}
            >
                <View
                    style={[
                        styles.sheet,
                        {
                            backgroundColor: c.card,
                            paddingTop: insets.top,
                            paddingBottom: insets.bottom,
                        },
                    ]}
                >
                    <View style={styles.sheetClose}>
                        <IconButton
                            label={t('common.close')}
                            onPress={() => setCartOpen(false)}
                        >
                            <X color={c.foreground} size={22} />
                        </IconButton>
                    </View>
                    <CartList
                        onCharge={charge}
                        onOpenLine={(index) => setLineSheet({ index })}
                        onCartDiscount={() => setDiscountOpen(true)}
                        onLevel={changeLevel}
                        {...(customersOn
                            ? {
                                  onCustomer: () => {
                                      setCartOpen(false);
                                      setCustomerOpen(true);
                                  },
                              }
                            : {})}
                        {...(mayTicket
                            ? {
                                  onSaveTicket: () => {
                                      setCartOpen(false);
                                      setSaveTicketOpen(true);
                                  },
                              }
                            : {})}
                        {...(mayMerge
                            ? {
                                  onSplit: () => {
                                      setCartOpen(false);
                                      setSplitOpen(true);
                                  },
                              }
                            : {})}
                    />
                </View>
            </Modal>

            <VariantSheet
                product={choosing}
                priceFor={priceFor}
                onClose={() => setChoosing(null)}
                onPick={(variant) => {
                    const product = choosing;
                    setChoosing(null);

                    if (product !== null) {
                        pick(product, variant, detail);
                    }
                }}
            />

            {lineSheet !== null &&
                (() => {
                    const index = 'index' in lineSheet ? lineSheet.index : null;
                    const line =
                        index === null
                            ? 'line' in lineSheet
                                ? lineSheet.line
                                : undefined
                            : cart.lines[index];

                    if (line === undefined) {
                        return null;
                    }

                    const variant =
                        line.variantId === null
                            ? undefined
                            : catalogue.variants.get(line.variantId);

                    return (
                        <LineSheet
                            key={
                                index === null
                                    ? `new:${line.key}`
                                    : `line:${index}`
                            }
                            line={line}
                            isNew={index === null}
                            packs={packsFor(line)}
                            priceFor={(packId) =>
                                variant === undefined
                                    ? null
                                    : priceFor(variant, packId)
                            }
                            onClose={() => setLineSheet(null)}
                            onSave={(next) => {
                                if (index === null) {
                                    cart.append(next);
                                } else {
                                    cart.update(index, next);
                                }

                                setLineSheet(null);
                            }}
                            {...(index === null
                                ? {}
                                : {
                                      onRemove: () => {
                                          cart.remove(index);
                                          setLineSheet(null);
                                      },
                                  })}
                        />
                    );
                })()}

            {amountOpen && (
                <AmountSheet
                    onClose={() => setAmountOpen(false)}
                    onAdd={(line) => {
                        cart.append(line);
                        setAmountOpen(false);
                    }}
                />
            )}

            {discountOpen && (
                <CartDiscountSheet onClose={() => setDiscountOpen(false)} />
            )}

            {shortOpen && (
                <ShortageSheet
                    short={short}
                    blocked={check === 'block'}
                    onSellAnyway={pay}
                    onClose={() => setShortOpen(false)}
                />
            )}

            {customersOn && (
                <CustomerSheet
                    visible={customerOpen}
                    onClose={() => setCustomerOpen(false)}
                    onAttach={(id, level) =>
                        cart.setCustomer(id, level, priceAtLevel)
                    }
                    onRemove={removeCustomer}
                />
            )}

            {levelToApprove !== null && (
                <Sheet
                    visible
                    title={t('approve.title')}
                    onClose={() => setLevelToApprove(null)}
                >
                    <ApprovalStep
                        reason={t('approve.level', {
                            level:
                                levels.find((l) => l.key === levelToApprove)
                                    ?.name ?? levelToApprove,
                        })}
                        approvers={approvers.filter((a) =>
                            mayApprove(a.rights, { priceLevel: true }),
                        )}
                        onApproved={(id) => {
                            cart.setLevel(levelToApprove, id, priceAtLevel);
                            setLevelToApprove(null);
                        }}
                        onCancel={() => setLevelToApprove(null)}
                    />
                </Sheet>
            )}

            {tickets.on && (
                <TicketsSheet
                    visible={ticketsOpen}
                    tickets={tickets}
                    load={(state) => loadTicket(state)}
                    {...(mayMerge ? { add: addTicket } : {})}
                    onClose={() => setTicketsOpen(false)}
                    onOpened={(opened) => {
                        setTicketsOpen(false);
                        setTicketNotice({
                            text: t('tickets.opened', { ticket: opened.title }),
                            ticket: opened,
                        });
                    }}
                    onAdded={(added) => {
                        setTicketsOpen(false);
                        setTicketNotice({
                            text: t('tickets.added', { ticket: added.title }),
                            ticket: added,
                        });
                    }}
                    onCopied={(title) => {
                        setTicketsOpen(false);
                        setTicketNotice({
                            text: t('tickets.copied', { ticket: title }),
                            ticket: null,
                        });
                    }}
                />
            )}

            {mayMerge && (
                <SplitTicketSheet
                    visible={splitOpen}
                    onClose={() => setSplitOpen(false)}
                    onSplit={(title) => {
                        setSplitOpen(false);
                        setTicketNotice({
                            text: t('tickets.splitDone', { ticket: title }),
                            ticket: null,
                        });
                    }}
                />
            )}

            <SaveTicketSheet
                visible={saveTicketOpen}
                onClose={() => setSaveTicketOpen(false)}
                onSaved={(title) => {
                    setSaveTicketOpen(false);
                    setTicketNotice({
                        text: t('tickets.saved', { ticket: title }),
                        ticket: null,
                    });
                }}
            />

            <CameraScanner
                visible={cameraOpen}
                onScan={handleScan}
                onClose={() => setCameraOpen(false)}
            />

            <ScanChoiceSheet
                choice={scanChoice}
                catalogue={catalogue}
                priceFor={(option) => priceFor(option.variant, option.packId)}
                onClose={() => setScanChoice(null)}
                onPick={(option) => {
                    setScanChoice(null);

                    if (option.variant.openPrice) {
                        setOpenItem({
                            product: option.product,
                            variant: option.variant,
                        });
                    } else {
                        addVariant(
                            option.product,
                            option.variant,
                            option.packId,
                        );
                    }
                }}
            />

            <PriceSheet
                item={openItem}
                currency={terms.currency}
                onClose={() => setOpenItem(null)}
                onAdd={(price) => {
                    if (openItem !== null) {
                        addVariant(
                            openItem.product,
                            openItem.variant,
                            null,
                            price,
                        );
                    }

                    setOpenItem(null);
                }}
            />
        </View>
    );
}

/** Variants share their product's tile; the till asks which one (ADR 0020). */
function VariantSheet({
    product,
    priceFor,
    onPick,
    onClose,
}: {
    product: Product | null;
    priceFor: (variant: Variant) => Money | null;
    onPick: (variant: Variant) => void;
    onClose: () => void;
}) {
    const { c } = useTheme();

    return (
        <Modal
            visible={product !== null}
            transparent
            animationType="fade"
            onRequestClose={onClose}
        >
            <Pressable style={styles.backdrop} onPress={onClose}>
                <Card style={styles.dialog}>
                    <Text variant="heading">{product?.name ?? ''}</Text>
                    <Text variant="muted">{t('sell.chooseVariant')}</Text>
                    <ScrollView style={styles.dialogList}>
                        {product?.variants.map((variant) => {
                            const price = priceFor(variant);

                            return (
                                <Pressable
                                    key={variant.id}
                                    accessibilityRole="button"
                                    disabled={
                                        !variant.openPrice && price === null
                                    }
                                    onPress={() => onPick(variant)}
                                    style={({ pressed }) => [
                                        styles.option,
                                        { borderColor: c.border },
                                        pressed && {
                                            backgroundColor: c.accent,
                                        },
                                    ]}
                                >
                                    <Text variant="label" style={styles.flex}>
                                        {variant.name ?? variant.sku}
                                    </Text>
                                    <Text variant="label">
                                        {variant.openPrice
                                            ? t('sell.typedPrice')
                                            : price === null
                                              ? ''
                                              : format(price)}
                                    </Text>
                                </Pressable>
                            );
                        })}
                    </ScrollView>
                    <Button
                        kind="text"
                        label={t('common.cancel')}
                        onPress={onClose}
                    />
                </Card>
            </Pressable>
        </Modal>
    );
}

/** PRD-06: a price typed at the till for an open-price item. */
function PriceSheet({
    item,
    currency,
    onAdd,
    onClose,
}: {
    item: { product: Product; variant: Variant } | null;
    currency: string;
    onAdd: (price: Money) => void;
    onClose: () => void;
}) {
    const [text, setText] = useState('');
    const price = parseAmount(text, currency);
    const name =
        item === null
            ? ''
            : [item.product.name, item.variant.name]
                  .filter(Boolean)
                  .join(' · ');

    return (
        <Modal
            visible={item !== null}
            transparent
            animationType="fade"
            onRequestClose={onClose}
        >
            <View style={styles.backdrop}>
                <Card style={styles.dialog}>
                    <Field
                        label={`${t('sell.enterPrice', { name })} (${currency})`}
                        value={text}
                        onChangeText={setText}
                        keyboardType="decimal-pad"
                        autoFocus
                    />
                    <Button
                        label={t('sell.add')}
                        disabled={price === null || price.minor <= 0}
                        onPress={() => {
                            if (price !== null) {
                                onAdd(price);
                                setText('');
                            }
                        }}
                    />
                    <Button
                        kind="text"
                        label={t('common.cancel')}
                        onPress={() => {
                            setText('');
                            onClose();
                        }}
                    />
                </Card>
            </View>
        </Modal>
    );
}

const styles = StyleSheet.create({
    screen: { flex: 1, flexDirection: 'row' },
    main: { flex: 1, minWidth: 0 },
    search: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        margin: spacing.md,
        marginBottom: spacing.sm,
        paddingLeft: spacing.md,
        borderWidth: 1,
        borderRadius: radius.md,
        minHeight: sizes.touch,
    },
    searchInput: {
        flex: 1,
        fontFamily: fonts.regular,
        fontSize: fontSizes.md,
        minHeight: sizes.touch,
    },
    chipRow: { flexGrow: 0 },
    chips: {
        gap: spacing.sm,
        paddingHorizontal: spacing.md,
        paddingBottom: spacing.sm,
    },
    grid: { paddingHorizontal: spacing.sm, paddingBottom: spacing.lg },
    empty: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.xl,
    },
    emptyText: { textAlign: 'center' },
    emptyCategory: {
        paddingHorizontal: spacing.md,
        paddingBottom: spacing.sm,
    },
    pane: { borderLeftWidth: StyleSheet.hairlineWidth },
    notice: {
        alignItems: 'flex-start',
        paddingHorizontal: spacing.md,
    },
    sheet: { flex: 1 },
    sheetClose: { alignItems: 'flex-end', paddingHorizontal: spacing.sm },
    backdrop: {
        flex: 1,
        backgroundColor: 'rgba(0, 0, 0, 0.4)',
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.lg,
    },
    dialog: { width: '100%', maxWidth: 420, gap: spacing.md },
    dialogList: { maxHeight: 360 },
    option: {
        flexDirection: 'row',
        alignItems: 'center',
        minHeight: sizes.touch,
        paddingHorizontal: spacing.sm,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    flex: { flex: 1 },
    count: {
        position: 'absolute',
        top: 2,
        right: 2,
        minWidth: 18,
        paddingHorizontal: 4,
        borderRadius: radius.pill,
        alignItems: 'center',
    },
});
