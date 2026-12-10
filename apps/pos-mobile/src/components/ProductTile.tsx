import { format } from '@pos/core';
import { tileColours, type TileColour } from '@pos/tokens';
import { memo, useState } from 'react';
import { Image, Pressable, StyleSheet, View } from 'react-native';
import { radius, spacing, useTheme } from '../theme';
import { Text } from '../ui';

/**
 * PRD-15, ADR 0020: a product's button, in its tile colour and shape, or
 * plain, with its image's thumbnail on top when the phone has the file
 * (ADR 0025 slice 7). Until the file arrives, or if it cannot be shown,
 * the tile looks as it did without one. Name and price, nothing else.
 */
export type TileModel = {
    id: string;
    name: string;
    price: string;
    colour: string | null;
    round: boolean;
    disabled: boolean;
    /** A local file of the tile image's thumbnail. */
    image: string | null;
};

export const ProductTile = memo(function ProductTile({
    tile,
    onPress,
    onLongPress,
}: {
    tile: TileModel;
    onPress: (id: string) => void;
    /** Opens the line sheet (ADR 0025). */
    onLongPress?: (id: string) => void;
}) {
    const { c, shadow } = useTheme();
    const [broken, setBroken] = useState<string | null>(null);
    const image =
        tile.image !== null && tile.image !== broken ? tile.image : null;
    const colour =
        tile.colour !== null && tile.colour in tileColours
            ? tileColours[tile.colour as TileColour]
            : null;
    const text = colour === null ? c.foreground : '#ffffff';

    return (
        <Pressable
            accessibilityRole="button"
            accessibilityLabel={`${tile.name}, ${tile.price}`}
            accessibilityState={{ disabled: tile.disabled }}
            disabled={tile.disabled}
            onPress={() => onPress(tile.id)}
            onLongPress={
                onLongPress === undefined
                    ? undefined
                    : () => onLongPress(tile.id)
            }
            delayLongPress={400}
            style={({ pressed }) => [
                styles.tile,
                {
                    backgroundColor: colour ?? c.card,
                    borderColor: colour ?? c.border,
                    borderRadius: tile.round ? 28 : radius.lg,
                    boxShadow: shadow.card,
                },
                pressed && styles.pressed,
                tile.disabled && styles.disabled,
            ]}
        >
            {image !== null && (
                <Image
                    source={{ uri: image }}
                    resizeMode="cover"
                    accessibilityIgnoresInvertColors
                    onError={() => setBroken(image)}
                    style={[
                        styles.image,
                        { borderRadius: tile.round ? 20 : radius.md },
                    ]}
                />
            )}
            <Text variant="label" color={text} numberOfLines={2}>
                {tile.name}
            </Text>
            <View style={styles.spacer} />
            <Text variant="heading" color={text} numberOfLines={1}>
                {tile.price}
            </Text>
        </Pressable>
    );
});

export function priceLabel(
    price: Parameters<typeof format>[0] | null,
    fallback: string,
): string {
    return price === null ? fallback : format(price);
}

const styles = StyleSheet.create({
    tile: {
        flex: 1,
        margin: spacing.xs,
        minHeight: 96,
        padding: spacing.md,
        borderWidth: StyleSheet.hairlineWidth,
    },
    spacer: { flex: 1, minHeight: spacing.sm },
    image: {
        width: '100%',
        aspectRatio: 4 / 3,
        maxHeight: 120,
        marginBottom: spacing.sm,
    },
    pressed: { opacity: 0.85, transform: [{ scale: 0.98 }] },
    disabled: { opacity: 0.45 },
});
