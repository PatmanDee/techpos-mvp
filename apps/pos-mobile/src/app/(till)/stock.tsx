import { FlashList } from '@shopify/flash-list';
import { Redirect } from 'expo-router';
import { Search } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import {
    Pressable,
    StyleSheet,
    TextInput,
    View,
    useWindowDimensions,
} from 'react-native';
import { useApp } from '../../app-state';
import { Sheet } from '../../components/Sheet';
import { StockAdjustSheet } from '../../components/StockAdjustSheet';
import { looksLikeBarcode } from '../../catalogue/search';
import { useRows } from '../../db/hooks';
import { plural, t } from '../../i18n';
import { widthClass } from '../../layout';
import { barcodeCandidates, cleanScan } from '../../scan/resolve';
import type { Direction } from '../../stock/adjust';
import {
    quantityText,
    signedThousandths,
    type StockStatus,
} from '../../stock/levels';
import { stockRows, type StockFilter } from '../../stock/list';
import { useStock, type StockItem } from '../../stock/StockProvider';
import { radius, spacing, useTheme } from '../../theme';
import { Button, Card, Chip, Text } from '../../ui';
import { when } from '../../when';

/**
 * ADR 0027 part 8 (INV-01, INV-03, INV-06, LOC-03): this shop's stock on
 * the till, behind the Pennant flag TillStock. Levels are the synced level
 * less this till's waiting uploads, "as of last sync"; never a cost. Find
 * an item by name, SKU or barcode (a scanner types into the search box),
 * then add or remove stock with a reason. Item details open in a sheet on
 * phones and beside the list from 840 dp.
 */
const FILTERS: StockFilter[] = ['all', 'low', 'out', 'below'];

export default function Stock() {
    const { db } = useApp();
    const stock = useStock();
    const { c } = useTheme();
    const { width } = useWindowDimensions();
    const wide = widthClass(width) === 'expanded';
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<StockFilter>('all');
    const [selected, setSelected] = useState<string | null>(null);
    const [adjusting, setAdjusting] = useState<Direction | null>(null);

    const code = looksLikeBarcode(query.trim()) ? cleanScan(query) : null;
    const candidates = code === null ? [] : barcodeCandidates(code);
    const barcodeRows = useRows<{ variant_id: string }>(
        db,
        `SELECT variant_id FROM variant_barcodes WHERE barcode IN (${candidates.map(() => '?').join(',') || "''"})`,
        candidates,
    );
    const rows = useMemo(
        () =>
            stockRows(
                stock.items.values(),
                stock.levels,
                code === null ? query : '',
                filter,
                code === null
                    ? new Set()
                    : new Set(barcodeRows.map((r) => r.variant_id)),
            ),
        [stock.items, stock.levels, query, code, filter, barcodeRows],
    );

    if (!stock.tabOn) {
        return <Redirect href="/sell" />;
    }

    const item = selected === null ? undefined : stock.items.get(selected);
    const panel =
        item === undefined ? null : (
            <StockItemPanel
                item={item}
                level={stock.levels.get(item.id)}
                hidden={stock.hidden.has(item.id)}
                onAdjust={setAdjusting}
            />
        );

    return (
        <View style={styles.screen}>
            <View style={styles.listPane}>
                <View
                    style={[
                        styles.search,
                        { borderColor: c.input, backgroundColor: c.card },
                    ]}
                >
                    <Search color={c.mutedForeground} size={20} />
                    <TextInput
                        value={query}
                        onChangeText={setQuery}
                        placeholder={t('stock.search')}
                        placeholderTextColor={c.mutedForeground}
                        style={[styles.searchInput, { color: c.foreground }]}
                        autoCorrect={false}
                        maxFontSizeMultiplier={1.3}
                    />
                </View>
                <View style={styles.chips}>
                    {FILTERS.map((f) => (
                        <Chip
                            key={f}
                            label={t(`stock.filter.${f}`)}
                            selected={filter === f}
                            onPress={() => setFilter(f)}
                        />
                    ))}
                </View>
                <AsOf />
                <FlashList
                    data={rows}
                    keyExtractor={(row) => row.item.id}
                    keyboardShouldPersistTaps="handled"
                    ListEmptyComponent={
                        <Text variant="muted">
                            {stock.items.size === 0
                                ? t('stock.none')
                                : t('stock.noneFound')}
                        </Text>
                    }
                    renderItem={({ item: row }) => (
                        <Pressable
                            accessibilityRole="button"
                            onPress={() => setSelected(row.item.id)}
                            style={[
                                styles.row,
                                { borderBottomColor: c.border },
                                wide &&
                                    selected === row.item.id && {
                                        backgroundColor: c.muted,
                                    },
                            ]}
                        >
                            <View style={styles.rowName}>
                                <Text variant="label" numberOfLines={2}>
                                    {row.item.name}
                                </Text>
                                <Text variant="muted">{row.item.sku}</Text>
                            </View>
                            <View style={styles.rowLevel}>
                                {stock.hidden.has(row.item.id) ? (
                                    <Text variant="muted">
                                        {t('stock.hidden')}
                                    </Text>
                                ) : (
                                    <>
                                        <Text variant="label">
                                            {t('stock.level', {
                                                quantity: quantityText(
                                                    row.level ?? 0n,
                                                ),
                                                unit: row.item.unit,
                                            })}
                                        </Text>
                                        <StatusPill status={row.status} />
                                    </>
                                )}
                            </View>
                        </Pressable>
                    )}
                />
            </View>

            {wide ? (
                <Card style={styles.detailPane}>
                    {panel ?? <Text variant="muted">{t('stock.choose')}</Text>}
                </Card>
            ) : (
                item !== undefined &&
                adjusting === null && (
                    <Sheet
                        visible
                        title={item.name}
                        onClose={() => setSelected(null)}
                    >
                        {panel}
                    </Sheet>
                )
            )}

            {item !== undefined && adjusting !== null && (
                <StockAdjustSheet
                    item={item}
                    direction={adjusting}
                    level={stock.levels.get(item.id)}
                    hidden={stock.hidden.has(item.id)}
                    onClose={() => setAdjusting(null)}
                />
            )}
        </View>
    );
}

/** "As of last sync, Today 14:02", and how many of this till's changes are still to upload. */
function AsOf() {
    const stock = useStock();

    return (
        <View style={styles.asOf}>
            <Text variant="muted">
                {stock.lastSyncedAt === null
                    ? t('stock.notSynced')
                    : t('stock.asOf', { when: when(stock.lastSyncedAt) })}
            </Text>
            {stock.waiting > 0 && (
                <Text variant="muted">
                    {plural('stock.waitingOne', 'stock.waiting', stock.waiting)}
                </Text>
            )}
        </View>
    );
}

function StatusPill({ status }: { status: StockStatus }) {
    const { c, tint } = useTheme();
    const colours = {
        below: tint.destructive,
        out: { background: c.secondary, foreground: c.secondaryForeground },
        low: tint.warning,
        ok: tint.success,
    }[status];

    return (
        <View style={[styles.pill, { backgroundColor: colours.background }]}>
            <Text variant="small" color={colours.foreground}>
                {t(`stock.status.${status}`)}
            </Text>
        </View>
    );
}

type Recent = {
    id: string;
    reason: string;
    quantity: string;
    occurred_at: string;
    created_at: string | null;
    person: string | null;
};

/** One item: its level here, its low-stock level, recent adjustments, and Add / Remove. */
function StockItemPanel({
    item,
    level,
    hidden,
    onAdjust,
}: {
    item: StockItem;
    level: bigint | undefined;
    /** CNT-04: in an open blind count, for someone who may not adjust stock. */
    hidden: boolean;
    onAdjust: (direction: Direction) => void;
}) {
    const { db } = useApp();
    const recent = useRows<Recent>(
        db,
        `SELECT a.id, a.reason, l.quantity, a.occurred_at, a.created_at, m.display_name AS person
           FROM stock_adjustment_lines l
           JOIN stock_adjustments a ON a.id = l.adjustment_id
           LEFT JOIN memberships m ON m.id = a.membership_id
          WHERE l.variant_id = ?
          ORDER BY a.occurred_at DESC LIMIT 10`,
        [item.id],
    );

    return (
        <View style={styles.panel}>
            <Text variant="muted">{t('stock.item.inShop')}</Text>
            <Text variant="title">
                {hidden
                    ? t('stock.hidden')
                    : t('stock.level', {
                          quantity: quantityText(level ?? 0n),
                          unit: item.unit,
                      })}
            </Text>
            {item.lowStockAt !== null && (
                <Text variant="muted">
                    {t('stock.item.lowAt', {
                        quantity: quantityText(levelOf(item.lowStockAt)),
                    })}
                </Text>
            )}
            <AsOf />
            <View style={styles.buttons}>
                <Button
                    kind="outline"
                    label={t('stock.item.remove')}
                    onPress={() => onAdjust('remove')}
                    style={styles.flex}
                />
                <Button
                    label={t('stock.item.add')}
                    onPress={() => onAdjust('add')}
                    style={styles.flex}
                />
            </View>
            <Text variant="label">{t('stock.item.recent')}</Text>
            {recent.length === 0 ? (
                <Text variant="muted">{t('stock.item.noRecent')}</Text>
            ) : (
                recent.map((row) => (
                    <View key={row.id} style={styles.recent}>
                        <Text>
                            {`${t(`stock.reason.${reasonKey(row.reason)}`)} · ${row.quantity.startsWith('-') ? '' : '+'}${quantityText(levelOf(row.quantity))}`}
                        </Text>
                        <Text variant="muted">
                            {[
                                when(row.occurred_at),
                                row.person,
                                row.created_at === null
                                    ? t('stock.item.waiting')
                                    : null,
                            ]
                                .filter((x): x is string => x !== null)
                                .join(' · ')}
                        </Text>
                    </View>
                ))
            )}
        </View>
    );
}

const REASONS = [
    'opening',
    'damaged',
    'expired',
    'theft',
    'own_use',
    'correction',
    'other',
] as const;

function reasonKey(reason: string): (typeof REASONS)[number] {
    return REASONS.find((r) => r === reason) ?? 'other';
}

/** A stored quantity as thousandths; 0 if it cannot be read. */
function levelOf(quantity: string): bigint {
    try {
        return signedThousandths(quantity);
    } catch {
        return 0n;
    }
}

const styles = StyleSheet.create({
    screen: { flex: 1, flexDirection: 'row' },
    listPane: { flex: 1, padding: spacing.md, gap: spacing.sm },
    detailPane: { width: 360, margin: spacing.md },
    search: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        borderWidth: 1,
        borderRadius: radius.md,
        paddingHorizontal: spacing.md,
        minHeight: 48,
    },
    searchInput: { flex: 1, fontSize: 16, paddingVertical: spacing.sm },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
    asOf: { gap: 2 },
    row: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.md,
        paddingVertical: spacing.sm,
        minHeight: 56,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    rowName: { flex: 1 },
    rowLevel: { alignItems: 'flex-end', gap: 4 },
    pill: {
        borderRadius: radius.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
    },
    panel: { gap: spacing.sm },
    buttons: { flexDirection: 'row', gap: spacing.sm },
    flex: { flex: 1 },
    recent: { gap: 2 },
});
