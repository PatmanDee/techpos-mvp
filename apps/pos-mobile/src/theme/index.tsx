import {
    colors,
    fontSizes,
    radius,
    shadows,
    sizes,
    spacing,
    tints,
    type Colours,
    type Scheme,
    type Shadows,
    type Tint,
    type TintName,
} from '@pos/tokens';
import { createContext, useContext, useMemo, type ReactNode } from 'react';
import { useColorScheme } from 'react-native';

/**
 * The Sneat look on the till (ADR 0025 section 3): tokens from
 * @pos/tokens, light and dark following the system unless Settings
 * overrides it.
 */
export type Appearance = 'system' | 'light' | 'dark';

export type Theme = {
    scheme: Scheme;
    c: Colours;
    shadow: Shadows;
    tint: Readonly<Record<TintName, Tint>>;
};

/** Public Sans (OFL), bundled through expo-font; Android needs a family per weight. */
export const fonts = {
    regular: 'PublicSans_400Regular',
    medium: 'PublicSans_500Medium',
    semibold: 'PublicSans_600SemiBold',
    bold: 'PublicSans_700Bold',
} as const;

export { fontSizes, radius, sizes, spacing };

const ThemeContext = createContext<Theme | null>(null);

export function ThemeProvider({
    appearance,
    children,
}: {
    appearance: Appearance;
    children: ReactNode;
}) {
    const system = useColorScheme();
    const scheme: Scheme =
        appearance === 'system'
            ? system === 'dark'
                ? 'dark'
                : 'light'
            : appearance;

    const theme = useMemo(
        () => ({
            scheme,
            c: colors[scheme],
            shadow: shadows[scheme],
            tint: tints[scheme],
        }),
        [scheme],
    );

    return (
        <ThemeContext.Provider value={theme}>{children}</ThemeContext.Provider>
    );
}

export function useTheme(): Theme {
    const theme = useContext(ThemeContext);

    if (theme === null) {
        throw new Error('useTheme needs a ThemeProvider.');
    }

    return theme;
}
