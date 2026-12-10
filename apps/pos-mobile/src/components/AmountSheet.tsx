import { format, fractionDigits, type TaxCategory } from '@pos/core';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { parseAmount, typeKey } from '../amount';
import type { CartLine } from '../cart/cart';
import { t, type MessageKey } from '../i18n';
import { uuidv7 } from '../ids';
import { pressKey } from '../keypad';
import { spacing } from '../theme';
import { useTill } from '../till/TillProvider';
import { Button, Chip, Field, Text } from '../ui';
import { AmountDisplay } from './AmountDisplay';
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
            <AmountDisplay unit={terms.currency} text={text} />
            <AmountPad
                decimal={fractionDigits(terms.currency) > 0}
                onKey={(key) =>
                    setText((x) =>
                        pressKey(
                            (y, k) => typeKey(y, k, terms.currency),
                            x,
                            key,
                        ),
                    )
                }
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
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
});
