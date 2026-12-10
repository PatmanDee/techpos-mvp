import { format, fractionDigits, type Discount, type Money } from '@pos/core';
import { Minus, Plus } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import { Pressable, StyleSheet, TextInput, View } from 'react-native';
import { keypadText, parseAmount, typeKey } from '../amount';
import type { CartLine } from '../cart/cart';
import { editedLine, keepsApproval } from '../cart/draft';
import { lineAmounts } from '../cart/totals';
import { t } from '../i18n';
import { pressKey } from '../keypad';
import { allowsFractions, step, typePercent, typeQuantity } from '../quantity';
import { fonts, fontSizes, radius, sizes, spacing, useTheme } from '../theme';
import { mayApprove, needsApproval, type Change } from '../till/rights';
import { useTill } from '../till/TillProvider';
import { Button, Chip, IconButton, Text } from '../ui';
import { AmountPad } from './AmountPad';
import { ApprovalStep } from './ApprovalStep';
import { Sheet } from './Sheet';

/**
 * The line sheet (POS-04, POS-05, POS-10, ADR 0025 section 6): quantity
 * with a stepper and the keypad (decimals only for measured units, ADR
 * 0020), single or pack, a price override, a line discount as a percentage
 * or an amount, a note, and remove. Above the cashier's limit, or for an
 * override without the permission, a manager approves with their PIN,
 * offline. Mount it with a key per line so it starts from that line.
 */
type Field = 'quantity' | 'price' | 'discount';
type DiscountMode = 'none' | 'percent' | 'amount';
export type PackOption = { id: string; name: string; price: Money | null };

export function LineSheet({
    line,
    isNew,
    packs,
    priceFor,
    onSave,
    onRemove,
    onClose,
}: {
    line: CartLine;
    isNew: boolean;
    /** The variant's sold packs, priced at the cart's level. */
    packs: readonly PackOption[];
    /** The till price of the single (null) or a pack at the cart's level. */
    priceFor: (packId: string | null) => Money | null;
    onSave: (line: CartLine) => void;
    onRemove?: () => void;
    onClose: () => void;
}) {
    const { c } = useTheme();
    const { terms, rights, approvers } = useTill();
    const currency = terms.currency;

    const [quantity, setQuantity] = useState(line.quantity);
    const [packId, setPackId] = useState(line.packId);
    const [priceText, setPriceText] = useState<string | null>(
        line.listPrice === undefined ? null : keypadText(line.unitPrice),
    );
    const [mode, setMode] = useState<DiscountMode>(
        line.discount === undefined
            ? 'none'
            : 'percent' in line.discount
              ? 'percent'
              : 'amount',
    );
    const [discountText, setDiscountText] = useState(
        line.discount === undefined
            ? ''
            : 'percent' in line.discount
              ? line.discount.percent
              : keypadText(line.discount.fixed),
    );
    const [note, setNote] = useState(line.note ?? '');
    const [field, setField] = useState<Field | null>(null);
    const [approving, setApproving] = useState<{
        line: CartLine;
        change: Change;
    } | null>(null);

    const typed = line.kind === 'custom' || line.typedPrice === true;
    const pack = packs.find((p) => p.id === packId) ?? null;
    const decimals = packId === null && allowsFractions(line.unit);
    const catalogue = typed ? null : priceFor(packId);

    const draft = useMemo(() => {
        const discount: Discount | undefined =
            mode === 'percent'
                ? discountText.replace(/\.$/, '') === '' ||
                  /^0*(\.0*)?$/.test(discountText)
                    ? undefined
                    : { percent: discountText.replace(/\.$/, '') }
                : mode === 'amount'
                  ? (() => {
                        const fixed = parseAmount(discountText, currency);

                        return fixed === null || fixed.minor === 0
                            ? undefined
                            : { fixed };
                    })()
                  : undefined;
        const price =
            priceText === null ? null : parseAmount(priceText, currency);
        const edited = editedLine(
            line,
            {
                quantity,
                pack: pack === null ? null : { id: pack.id, name: pack.name },
                price: price !== null && price.minor > 0 ? price : null,
                discount,
                note,
            },
            catalogue,
        );

        if (edited === null) {
            return null;
        }

        try {
            return { line: edited, amounts: lineAmounts(edited, terms) };
        } catch {
            return null;
        }
    }, [
        line,
        quantity,
        pack,
        priceText,
        mode,
        discountText,
        note,
        catalogue,
        currency,
        terms,
    ]);

    const onKey = (key: string): void => {
        if (field === 'quantity') {
            setQuantity((q) =>
                pressKey((x, k) => typeQuantity(x, k, decimals), q, key),
            );
        } else if (field === 'price') {
            setPriceText((p) =>
                pressKey((x, k) => typeKey(x, k, currency), p ?? '', key),
            );
        } else if (field === 'discount') {
            setDiscountText((d) =>
                pressKey(
                    (x, k) =>
                        mode === 'percent'
                            ? typePercent(x, k)
                            : typeKey(x, k, currency),
                    d,
                    key,
                ),
            );
        }
    };
    // The point where the field takes decimals, otherwise 00 (slice 5).
    const padDecimal =
        field === 'quantity'
            ? decimals
            : field === 'discount' && mode === 'percent'
              ? true
              : fractionDigits(currency) > 0;

    const save = (): void => {
        if (draft === null) {
            return;
        }

        const change: Change = {
            overridden: draft.line.listPrice !== undefined,
            discount: {
                amount: draft.amounts.discount,
                base: draft.amounts.gross,
            },
        };
        const { approvedBy: _approvedBy, ...unapproved } = draft.line;

        if (!needsApproval(rights, change)) {
            onSave(unapproved);
        } else if (keepsApproval(line, draft.line)) {
            onSave(draft.line);
        } else {
            setField(null);
            setApproving({ line: unapproved, change });
        }
    };

    if (approving !== null) {
        const reason =
            approving.change.overridden === true &&
            !rights.permissions.has('sales.price_override')
                ? t('approve.price')
                : t('approve.discount', { percent: rights.maxDiscountPercent });

        return (
            <Sheet visible title={t('approve.title')} onClose={onClose}>
                <ApprovalStep
                    reason={reason}
                    approvers={approvers.filter((a) =>
                        mayApprove(a.rights, approving.change),
                    )}
                    onApproved={(id) =>
                        onSave({ ...approving.line, approvedBy: id })
                    }
                    onCancel={() => setApproving(null)}
                />
            </Sheet>
        );
    }

    const box = (which: Field, text: string, label: string) => (
        <Pressable
            accessibilityRole="button"
            accessibilityLabel={label}
            onPress={() => setField(field === which ? null : which)}
            style={[
                styles.box,
                {
                    borderColor: field === which ? c.primary : c.input,
                    backgroundColor: c.card,
                },
            ]}
        >
            <Text style={styles.boxText}>{text === '' ? '0' : text}</Text>
        </Pressable>
    );

    return (
        <Sheet
            visible
            title={line.name}
            onClose={onClose}
            footer={
                <>
                    <Text variant="label" style={styles.right}>
                        {draft === null
                            ? ''
                            : t('line.total', {
                                  amount: format(draft.amounts.amount),
                              })}
                    </Text>
                    <Button
                        label={isNew ? t('line.addToCart') : t('line.save')}
                        disabled={draft === null}
                        onPress={save}
                    />
                    {onRemove !== undefined && (
                        <Button
                            kind="text"
                            label={t('line.remove')}
                            onPress={onRemove}
                        />
                    )}
                </>
            }
        >
            <View style={styles.row}>
                <Text variant="label" style={styles.flex}>
                    {t('line.quantity')}
                    {line.unit === 'each' ? '' : ` (${line.unit})`}
                </Text>
                <IconButton
                    label={t('cart.decrease', { name: line.name })}
                    onPress={() =>
                        setQuantity(
                            (q) =>
                                step(
                                    q === '' ? '0' : q.replace(/\.$/, ''),
                                    -1,
                                ) ?? q,
                        )
                    }
                >
                    <Minus color={c.primary} size={20} />
                </IconButton>
                {box('quantity', quantity, t('line.quantity'))}
                <IconButton
                    label={t('cart.increase', { name: line.name })}
                    onPress={() =>
                        setQuantity(
                            (q) =>
                                step(
                                    q === '' ? '0' : q.replace(/\.$/, ''),
                                    1,
                                ) ?? q,
                        )
                    }
                >
                    <Plus color={c.primary} size={20} />
                </IconButton>
            </View>

            {packs.length > 0 && (
                <View style={styles.chips}>
                    <Chip
                        label={chipLabel(t('line.single'), priceFor(null))}
                        selected={packId === null}
                        onPress={() => {
                            setPackId(null);
                            setPriceText(null);
                        }}
                    />
                    {packs.map((p) => (
                        <Chip
                            key={p.id}
                            label={chipLabel(p.name, p.price)}
                            selected={packId === p.id}
                            disabled={p.price === null}
                            onPress={() => {
                                setPackId(p.id);
                                setPriceText(null);
                                setQuantity((q) => q.split('.')[0] || '1');
                            }}
                        />
                    ))}
                </View>
            )}

            <View style={styles.row}>
                <Text variant="label" style={styles.flex}>
                    {t('line.price')}
                </Text>
                {priceText === null ? (
                    <>
                        <Text variant="label">
                            {format(catalogue ?? line.unitPrice)}
                        </Text>
                        <Chip
                            label={t('line.changePrice')}
                            selected={false}
                            onPress={() => {
                                setPriceText('');
                                setField('price');
                            }}
                        />
                    </>
                ) : (
                    <>
                        <Text variant="muted">{currency}</Text>
                        {box('price', priceText, t('line.price'))}
                    </>
                )}
            </View>
            {priceText !== null && !typed && catalogue !== null && (
                <View style={styles.row}>
                    <Text variant="muted" style={styles.flex}>
                        {t('line.tillPrice', { amount: format(catalogue) })}
                    </Text>
                    <Chip
                        label={t('line.keepPrice')}
                        selected={false}
                        onPress={() => {
                            setPriceText(null);
                            setField(null);
                        }}
                    />
                </View>
            )}

            <Text variant="label">{t('line.discount')}</Text>
            <View style={styles.chips}>
                {(['none', 'percent', 'amount'] as const).map((m) => (
                    <Chip
                        key={m}
                        label={
                            m === 'none'
                                ? t('line.noDiscount')
                                : m === 'percent'
                                  ? t('line.percent')
                                  : currency
                        }
                        selected={mode === m}
                        onPress={() => {
                            setMode(m);
                            setDiscountText('');
                            setField(m === 'none' ? null : 'discount');
                        }}
                    />
                ))}
                {mode !== 'none' &&
                    box('discount', discountText, t('line.discount'))}
            </View>
            {draft !== null && draft.amounts.discount.minor > 0 && (
                <Text variant="muted">
                    {t('line.discountOff', {
                        amount: format(draft.amounts.discount),
                    })}
                </Text>
            )}

            {field !== null && <AmountPad decimal={padDecimal} onKey={onKey} />}

            <Text variant="label">{t('line.note')}</Text>
            <TextInput
                value={note}
                onChangeText={setNote}
                onFocus={() => setField(null)}
                placeholder={t('line.notePlaceholder')}
                placeholderTextColor={c.mutedForeground}
                maxLength={255}
                maxFontSizeMultiplier={1.3}
                style={[
                    styles.note,
                    { color: c.foreground, borderColor: c.input },
                ]}
            />
        </Sheet>
    );
}

function chipLabel(name: string, price: Money | null): string {
    return price === null ? name : `${name} · ${format(price)}`;
}

const styles = StyleSheet.create({
    row: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
    flex: { flex: 1 },
    right: { textAlign: 'right' },
    chips: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        alignItems: 'center',
        gap: spacing.sm,
    },
    box: {
        minWidth: 96,
        minHeight: sizes.touch,
        borderWidth: 1,
        borderRadius: radius.md,
        paddingHorizontal: spacing.md,
        alignItems: 'flex-end',
        justifyContent: 'center',
    },
    boxText: { fontFamily: fonts.semibold, fontSize: fontSizes.lg },
    note: {
        borderWidth: 1,
        borderRadius: radius.md,
        minHeight: sizes.touch,
        paddingHorizontal: spacing.md,
        fontFamily: fonts.regular,
        fontSize: fontSizes.md,
    },
});
