import { format, type TaxCategory } from '@pos/core';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { parseAmount, typeKey } from '../amount';
import type { CartLine } from '../cart/cart';
import { t, type MessageKey } from '../i18n';
import { uuidv7 } from '../ids';
import { fonts, radius, sizes, spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import { Button, Chip, Field, Text } from '../ui';
import { AmountPad } from './AmountPad';
import { Sheet } from './Sheet';

/**
 * "+ Amount" (POS-06, ADR 0025): a custom amount with a name, keyed in the
 * sale currency on the keypad. Standard-rated unless the cashier picks
 * another VAT category the till has a rate for. Priced like any item, so
 * the business's tax-inclusive setting applies.
 */
export function AmountSheet({
    onAdd,
    onClose,
}: {
    onAdd: (line: CartLine) => void;
    onClose: () => void;
}) {
    const { c } = useTheme();
    const { terms, taxCategories } = useTill();
    const [text, setText] = useState('');
    const [name, setName] = useState('');
    const [category, setCategory] = useState<TaxCategory | null>(
        taxCategories[0] ?? null,
    );
    const amount = parseAmount(text, terms.currency);
    const ready = amount !== null && amount.minor > 0 && category !== null;

    return (
        <Sheet
            visible
            title={t('amount.title')}
            onClose={onClose}
            footer={
                <Button
                    label={
                        ready
                            ? t('amount.add', { amount: format(amount) })
                            : t('sell.add')
                    }
                    disabled={!ready}
                    onPress={() => {
                        if (!ready) {
                            return;
                        }

                        const label = name.trim() || t('amount.defaultName');
                        onAdd({
                            key: `amount:${uuidv7()}`,
                            variantId: null,
                            packId: null,
                            name: label,
                            baseName: label,
                            unit: 'each',
                            unitPrice: amount,
                            quantity: '1',
                            taxCategory: category,
                            kind: 'custom',
                        });
                    }}
                />
            }
        >
            <View
                style={[
                    styles.display,
                    { borderColor: c.primary, backgroundColor: c.card },
                ]}
            >
                <Text variant="muted">{terms.currency}</Text>
                <Text style={styles.amount}>{text === '' ? '0' : text}</Text>
            </View>
            <AmountPad
                onKey={(key) => setText((x) => typeKey(x, key, terms.currency))}
            />
            <Field
                label={t('amount.name')}
                value={name}
                onChangeText={setName}
                placeholder={t('amount.defaultName')}
                maxLength={255}
            />
            <Text variant="label">{t('amount.vat')}</Text>
            <View style={styles.chips}>
                {taxCategories.map((cat) => (
                    <Chip
                        key={cat.code}
                        label={vatLabel(cat)}
                        selected={category?.code === cat.code}
                        onPress={() => setCategory(cat)}
                    />
                ))}
            </View>
        </Sheet>
    );
}

export function vatLabel(category: TaxCategory): string {
    const key = `vat.${category.code}`;

    return ['vat.standard', 'vat.zero_rated', 'vat.exempt'].includes(key)
        ? t(key as MessageKey, { rate: category.rate })
        : category.code;
}

const styles = StyleSheet.create({
    display: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        borderWidth: 1,
        borderRadius: radius.md,
        minHeight: sizes.button,
        paddingHorizontal: spacing.md,
    },
    amount: { fontFamily: fonts.semibold, fontSize: 28 },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
});
