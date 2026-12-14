import { FlashList } from '@shopify/flash-list';
import { Redirect, useFocusEffect } from 'expo-router';
import { ArrowLeft, ScanBarcode, Search } from 'lucide-react-native';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Keyboard, Pressable, StyleSheet, TextInput, View } from 'react-native';
import { useApp } from '../../app-state';
import { scanHits } from '../../catalogue/catalogue';
import { looksLikeBarcode } from '../../catalogue/search';
import {
    CameraScanner,
    type ScanFeedback,
} from '../../components/CameraScanner';
import { ScannerInput } from '../../components/ScannerInput';
import { Sheet } from '../../components/Sheet';
import {
    countLabel,
    countLines,
    countList,
    countProblem,
    entryToSet,
    isBlind,
    openCounts,
    progress,
    type CountEntryRow,
    type CountFilter,
    type CountItemRow,
    type CountLine,
    type CountMode,
    type CountRow,
} from '../../count/count';
import { saveCountEntry } from '../../count/save';
import { resolveCountScan } from '../../count/scan';
import { useRows } from '../../db/hooks';
import { plural, t } from '../../i18n';
import { thousandths } from '../../quantity';
import { barcodeCandidates, cleanScan } from '../../scan/resolve';
import { quantityText } from '../../stock/levels';
import { useStock, type StockItem } from '../../stock/StockProvider';
import { radius, spacing, useTheme } from '../../theme';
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
 * Stage 5 slice 4b, ADR 0029 part 4b (CNT-02, CNT-03, CNT-04, CNT-05):
 * counting stock on the till, offline. The shop's open counts; in one, the
 * items with "your count" and everyone's total, never what was expected.
 * A scan (keyboard-wedge scanner or the camera) adds one, or a pack's
 * units; tapping an item adds a typed amount or sets "your count", saved
 * as the difference so other people's counts stay. Each entry waits in the
 * upload queue and is dated when it was counted. A count in review takes
 * no more counts. Behind TillStockCount, with stock.count.
 */
const FILTERS: CountFilter[] = ['all', 'todo', 'done'];

export default function Count() {
    const { db, session, cashier, touch } = useApp();
    const stock = useStock();
    const storeId = session?.device.store_id ?? '';
    const membershipId = cashier?.membershipId ?? null;
    const counts = useRows<CountRow>(
        db,
        `SELECT id, number, kind, blind, status, note, started_at FROM stock_counts
          WHERE store_id = ? AND status IN ('counting', 'review')`,
        [storeId],
    );
    const open = useMemo(() => openCounts(counts), [counts]);
    const [chosen, setChosen] = useState<string | null>(null);
    const count =
        open.find((c) => c.id === chosen) ??
        (open.length === 1 ? open[0] : undefined);

    if (!stock.countOn) {
        return <Redirect href="/sell" />;
    }

    if (count === undefined) {
        return (
            <CountChooser
                counts={open}
                onChoose={(id) => {
                    touch();
                    setChosen(id);
                }}
            />
        );
    }

    return (
        <CountScreen
            key={count.id}
            count={count}
            membershipId={membershipId}
            onBack={open.length > 1 ? () => setChosen(null) : null}
        />
    );
}

/** More than one count open in the shop: pick one. */
function CountChooser({
    counts,
    onChoose,
}: {
    counts: CountRow[];
    onChoose: (id: string) => void;
}) {
    const { c } = useTheme();

    return (
        <View style={styles.pane}>
            <Text variant="heading">{t('count.choose')}</Text>
            {counts.length === 0 && (
                <Text variant="muted">{t('count.none')}</Text>
            )}
            {counts.map((count) => (
                <Pressable
                    key={count.id}
                    accessibilityRole="button"
                    onPress={() => onChoose(count.id)}
                    style={[
                        styles.countCard,
                        { borderColor: c.border, backgroundColor: c.card },
                    ]}
                >
                    <CountTitle count={count} />
                    {count.note !== null && count.note !== '' && (
                        <Text variant="muted">{count.note}</Text>
                    )}
                </Pressable>
            ))}
        </View>
    );
}

/** "CNT-000004 · Full count · Blind · Counting" */
function CountTitle({ count }: { count: CountRow }) {
    const { c, tint } = useTheme();
    const review = count.status === 'review';
    const pill = review ? tint.warning : tint.primary;

    return (
        <View style={styles.titleRow}>
            <Text variant="label">{countLabel(count.number)}</Text>
            <Text variant="muted">
                {t(`count.kind.${kindKey(count.kind)}`)}
            </Text>
            {isBlind(count) && (
                <View style={[styles.pill, { backgroundColor: c.secondary }]}>
                    <Text variant="small" color={c.secondaryForeground}>
                        {t('count.blind')}
                    </Text>
                </View>
            )}
            <View style={[styles.pill, { backgroundColor: pill.background }]}>
                <Text variant="small" color={pill.foreground}>
                    {t(
                        review
                            ? 'count.status.review'
                            : 'count.status.counting',
                    )}
                </Text>
            </View>
        </View>
    );
}

function CountScreen({
    count,
    membershipId,
    onBack,
}: {
    count: CountRow;
    membershipId: string | null;
    onBack: (() => void) | null;
}) {
    const { db, session, touch } = useApp();
    const stock = useStock();
    const { c } = useTheme();
    const counting = count.status === 'counting';
    const items = useRows<CountItemRow>(
        db,
        'SELECT count_id, variant_id, round, added_during_count FROM stock_count_items WHERE count_id = ?',
        [count.id],
        500,
    );
    const entries = useRows<CountEntryRow>(
        db,
        `SELECT count_id, variant_id, round, quantity, membership_id, flag, created_at
           FROM stock_count_entries WHERE count_id = ?`,
        [count.id],
        250,
    );
    const lines = useMemo(
        () => countLines(count.id, items, entries, membershipId),
        [count.id, items, entries, membershipId],
    );
    const done = progress(lines.values());
    const waiting = [...lines.values()].reduce((n, l) => n + l.waiting, 0);

    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<CountFilter>('all');
    const [searchFocused, setSearchFocused] = useState(false);
    const [screenFocused, setScreenFocused] = useState(false);
    const [cameraOpen, setCameraOpen] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);
    const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(
        null,
    );

    const code = looksLikeBarcode(query.trim()) ? cleanScan(query) : null;
    const candidates = code === null ? [] : barcodeCandidates(code);
    const barcodeRows = useRows<{ variant_id: string }>(
        db,
        `SELECT variant_id FROM variant_barcodes WHERE barcode IN (${candidates.map(() => '?').join(',') || "''"})`,
        candidates,
    );
    const rows = useMemo(
        () =>
            countList(
                lines,
                stock.items,
                code === null ? query : '',
                filter,
                code === null
                    ? new Set()
                    : new Set(barcodeRows.map((r) => r.variant_id)),
            ),
        [lines, stock.items, query, code, filter, barcodeRows],
    );

    useFocusEffect(
        useCallback(() => {
            setScreenFocused(true);

            return () => setScreenFocused(false);
        }, []),
    );

    useEffect(() => {
        const sub = Keyboard.addListener('keyboardDidHide', () =>
            setSearchFocused(false),
        );

        return () => sub.remove();
    }, []);

    const add = useCallback(
        async (variantId: string, quantity: bigint): Promise<bigint | null> => {
            if (session === null || membershipId === null) {
                return null;
            }

            const line = lines.get(variantId);
            await saveCountEntry(db, session, membershipId, {
                countId: count.id,
                variantId,
                round: line?.round ?? 1,
                quantity,
            });

            return (line?.mine ?? 0n) + quantity;
        },
        [db, session, membershipId, count.id, lines],
    );

    // One path for the hidden scanner input and the camera (POS-02, CNT-02).
    const handleScan = useCallback(
        async (raw: string): Promise<ScanFeedback> => {
            touch();

            if (!counting) {
                return { ok: false, text: t('count.scan.closed') };
            }

            const scanned = cleanScan(raw) ?? '';
            const result = resolveCountScan(
                scanned,
                scanned === ''
                    ? { barcodes: [], skus: [] }
                    : await scanHits(db, scanned),
                stock.items,
                stock.packFactors,
            );

            switch (result.kind) {
                case 'add': {
                    const mine = await add(result.variantId, result.units);
                    const item = stock.items.get(result.variantId);

                    return mine === null
                        ? { ok: false, text: t('count.scan.closed') }
                        : {
                              ok: true,
                              text: t('count.scanned', {
                                  name: item?.name ?? result.variantId,
                                  quantity: quantityText(mine),
                              }),
                          };
                }
                case 'choose':
                    setQuery(result.code);

                    return { close: true };
                case 'notStocked':
                    return {
                        ok: false,
                        text: t('count.scan.notStocked', { code: result.code }),
                    };
                case 'unknown':
                    return {
                        ok: false,
                        text: t('count.scan.unknown', { code: result.code }),
                    };
            }
        },
        [touch, counting, db, stock.items, stock.packFactors, add],
    );

    const onScannerCode = useCallback(
        (scanned: string) => {
            void handleScan(scanned).then((feedback) => {
                if ('close' in feedback) {
                    setNotice({
                        ok: true,
                        text: t('count.scan.choose', { code: scanned }),
                    });
                } else {
                    setNotice(feedback);
                }
            });
        },
        [handleScan],
    );

    const scannerActive =
        screenFocused &&
        counting &&
        !searchFocused &&
        !cameraOpen &&
        editing === null;
    const editingItem = editing === null ? undefined : stock.items.get(editing);
    const editingLine = editing === null ? undefined : lines.get(editing);

    return (
        <View style={styles.pane}>
            <View style={styles.titleRow}>
                {onBack !== null && (
                    <IconButton label={t('count.back')} onPress={onBack}>
                        <ArrowLeft color={c.foreground} size={22} />
                    </IconButton>
                )}
                <CountTitle count={count} />
            </View>
            <Text variant="muted">{t('count.progress', done)}</Text>
            {waiting > 0 && (
                <Text variant="muted">
                    {plural('count.waitingOne', 'count.waiting', waiting)}
                </Text>
            )}
            {!counting && (
                <Card>
                    <Text>{t('count.review')}</Text>
                </Card>
            )}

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
                    onFocus={() => setSearchFocused(true)}
                    onBlur={() => setSearchFocused(false)}
                    placeholder={t('count.search')}
                    placeholderTextColor={c.mutedForeground}
                    style={[styles.searchInput, { color: c.foreground }]}
                    autoCorrect={false}
                    maxFontSizeMultiplier={1.3}
                />
                {counting && (
                    <IconButton
                        label={t('count.scan')}
                        onPress={() => {
                            setNotice(null);
                            setCameraOpen(true);
                        }}
                    >
                        <ScanBarcode color={c.primary} size={22} />
                    </IconButton>
                )}
            </View>
            <ScannerInput active={scannerActive} onCode={onScannerCode} />
            {notice !== null && (
                <Text variant="muted" color={notice.ok ? c.success : c.warning}>
                    {notice.text}
                </Text>
            )}
            <View style={styles.chips}>
                {FILTERS.map((f) => (
                    <Chip
                        key={f}
                        label={t(`count.filter.${f}`)}
                        selected={filter === f}
                        onPress={() => setFilter(f)}
                    />
                ))}
            </View>

            <FlashList
                data={rows}
                keyExtractor={(row) => row.item.id}
                keyboardShouldPersistTaps="handled"
                ListEmptyComponent={
                    <Text variant="muted">{t('count.noneFound')}</Text>
                }
                renderItem={({ item: row }) => (
                    <CountItemRow
                        item={row.item}
                        line={row.line}
                        onPress={
                            counting
                                ? () => {
                                      touch();
                                      setEditing(row.item.id);
                                  }
                                : null
                        }
                    />
                )}
            />

            {editingItem !== undefined && editingLine !== undefined && (
                <CountSheet
                    item={editingItem}
                    line={editingLine}
                    onSave={async (quantity) => {
                        await add(editingItem.id, quantity);
                        setEditing(null);
                    }}
                    onClose={() => setEditing(null)}
                />
            )}

            <CameraScanner
                visible={cameraOpen}
                onScan={handleScan}
                onClose={() => setCameraOpen(false)}
            />
        </View>
    );
}

function CountItemRow({
    item,
    line,
    onPress,
}: {
    item: StockItem;
    line: CountLine;
    onPress: (() => void) | null;
}) {
    const { c, tint } = useTheme();

    return (
        <Pressable
            accessibilityRole="button"
            disabled={onPress === null}
            onPress={onPress ?? undefined}
            style={[styles.row, { borderBottomColor: c.border }]}
        >
            <View style={styles.rowName}>
                <Text variant="label" numberOfLines={2}>
                    {item.name}
                </Text>
                <Text variant="muted">{item.sku}</Text>
                <View style={styles.badges}>
                    {line.added && (
                        <View
                            style={[
                                styles.pill,
                                { backgroundColor: c.secondary },
                            ]}
                        >
                            <Text variant="small" color={c.secondaryForeground}>
                                {t('count.added')}
                            </Text>
                        </View>
                    )}
                    {line.round > 1 && (
                        <View
                            style={[
                                styles.pill,
                                { backgroundColor: tint.warning.background },
                            ]}
                        >
                            <Text
                                variant="small"
                                color={tint.warning.foreground}
                            >
                                {t('count.recount')}
                            </Text>
                        </View>
                    )}
                </View>
            </View>
            <View style={styles.rowCount}>
                <Text variant="label">
                    {line.mine === null
                        ? t('count.mineNone')
                        : t('count.mine', {
                              quantity: `${quantityText(line.mine)} ${item.unit}`,
                          })}
                </Text>
                <Text variant="muted">
                    {line.total === null
                        ? t('count.notCounted')
                        : t('count.total', {
                              quantity: quantityText(line.total),
                          })}
                </Text>
            </View>
        </Pressable>
    );
}

/** Add an amount, or set "your count" (saved as the difference). */
function CountSheet({
    item,
    line,
    onSave,
    onClose,
}: {
    item: StockItem;
    line: CountLine;
    onSave: (quantity: bigint) => Promise<void>;
    onClose: () => void;
}) {
    const [mode, setMode] = useState<CountMode>('add');
    const [text, setText] = useState('');
    const [saving, setSaving] = useState(false);
    const problem = text === '' ? null : countProblem(text, item.unit, mode);
    const value =
        text === '' || problem !== null
            ? null
            : thousandths(text.replace(/\.$/, ''));
    const mine = line.mine ?? 0n;
    const change =
        value === null
            ? null
            : mode === 'add'
              ? value
              : entryToSet(line.mine, value);
    const after = change === null ? null : mine + change;

    return (
        <Sheet
            visible
            title={item.name}
            onClose={onClose}
            footer={
                <Button
                    label={t('count.sheet.save')}
                    disabled={saving || change === null}
                    onPress={() => {
                        if (change === null) {
                            return;
                        }

                        setSaving(true);
                        void onSave(change).finally(() => setSaving(false));
                    }}
                />
            }
        >
            <View style={styles.chips}>
                {(['add', 'set'] as const).map((m) => (
                    <Chip
                        key={m}
                        label={t(`count.sheet.${m}`)}
                        selected={mode === m}
                        onPress={() => setMode(m)}
                    />
                ))}
            </View>
            <Field
                label={t('count.sheet.howMany', { unit: item.unit })}
                value={text}
                onChangeText={(next) => setText(next.replace(',', '.'))}
                keyboardType="decimal-pad"
                autoFocus
            />
            <ErrorText message={problem === null ? null : t(problem)} />
            {after !== null && (
                <Text variant="muted">
                    {t('count.sheet.after', {
                        mine: quantityText(mine),
                        after: quantityText(after),
                    })}
                </Text>
            )}
        </Sheet>
    );
}

function kindKey(kind: string): 'full' | 'partial' | 'cycle' {
    return kind === 'partial' || kind === 'cycle' ? kind : 'full';
}

const styles = StyleSheet.create({
    pane: { flex: 1, padding: spacing.md, gap: spacing.sm },
    countCard: {
        borderWidth: 1,
        borderRadius: radius.md,
        padding: spacing.md,
        gap: spacing.xs,
    },
    titleRow: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        alignItems: 'center',
        gap: spacing.sm,
    },
    search: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        borderWidth: 1,
        borderRadius: radius.md,
        paddingLeft: spacing.md,
        minHeight: 48,
    },
    searchInput: { flex: 1, fontSize: 16, paddingVertical: spacing.sm },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
    row: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.md,
        paddingVertical: spacing.sm,
        minHeight: 56,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    rowName: { flex: 1, gap: 2 },
    rowCount: { alignItems: 'flex-end', gap: 2 },
    badges: { flexDirection: 'row', gap: spacing.xs },
    pill: {
        borderRadius: radius.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
    },
});
