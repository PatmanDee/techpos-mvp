import { format, type Money } from '@pos/core';
import { Pressable, StyleSheet } from 'react-native';
import type { Catalogue } from '../catalogue/build';
import { t } from '../i18n';
import type { ScanOption } from '../scan/resolve';
import { sizes, spacing, useTheme } from '../theme';
import { Button, Text } from '../ui';
import { Sheet } from './Sheet';

/** The name a cart line would get: product, variant and pack. */
export function optionName(option: ScanOption, catalogue: Catalogue): string {
    const pack =
        option.packId === null ? undefined : catalogue.packs.get(option.packId);

    return [option.product.name, option.variant.name, pack?.name]
        .filter(Boolean)
        .join(' · ');
}

/**
 * POS-02: a scanned code that matches more than one item on this till.
 * Barcodes are unique per business, so this only happens for a moment
 * while a sync moves a barcode, or for an SKU several variants share.
 */
export function ScanChoiceSheet({
    choice,
    catalogue,
    priceFor,
    onPick,
    onClose,
}: {
    choice: { code: string; options: ScanOption[] } | null;
    catalogue: Catalogue;
    priceFor: (option: ScanOption) => Money | null;
    onPick: (option: ScanOption) => void;
    onClose: () => void;
}) {
    const { c } = useTheme();

    return (
        <Sheet
            visible={choice !== null}
            title={t('scan.choose', { code: choice?.code ?? '' })}
            onClose={onClose}
            footer={
                <Button
                    kind="text"
                    label={t('common.cancel')}
                    onPress={onClose}
                />
            }
        >
            <Text variant="muted">{t('scan.chooseHint')}</Text>
            {choice?.options.map((option) => {
                const price = priceFor(option);

                return (
                    <Pressable
                        key={`${option.variant.id}:${option.packId ?? ''}`}
                        accessibilityRole="button"
                        disabled={!option.variant.openPrice && price === null}
                        onPress={() => onPick(option)}
                        style={({ pressed }) => [
                            styles.option,
                            { borderColor: c.border },
                            pressed && { backgroundColor: c.accent },
                        ]}
                    >
                        <Text variant="label" style={styles.flex}>
                            {optionName(option, catalogue)}
                        </Text>
                        <Text variant="label">
                            {option.variant.openPrice
                                ? t('sell.typedPrice')
                                : price === null
                                  ? ''
                                  : format(price)}
                        </Text>
                    </Pressable>
                );
            })}
        </Sheet>
    );
}

const styles = StyleSheet.create({
    option: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        minHeight: sizes.touch,
        paddingHorizontal: spacing.sm,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    flex: { flex: 1 },
});
