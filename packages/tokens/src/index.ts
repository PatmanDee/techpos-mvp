/**
 * @pos/tokens: the Sneat look (MIT material only) shared by the back office
 * and every till (ADR 0024, ADR 0025 section 3). Values are copied from
 * apps/platform/resources/css/app.css; tests/drift.test.ts fails when the
 * two differ.
 */

export type Scheme = 'light' | 'dark';

export type Colours = {
    background: string;
    foreground: string;
    card: string;
    cardForeground: string;
    popover: string;
    popoverForeground: string;
    primary: string;
    primaryForeground: string;
    primaryHover: string;
    secondary: string;
    secondaryForeground: string;
    muted: string;
    mutedForeground: string;
    accent: string;
    accentForeground: string;
    destructive: string;
    destructiveForeground: string;
    success: string;
    warning: string;
    info: string;
    border: string;
    input: string;
    ring: string;
};

export const colors: Readonly<Record<Scheme, Readonly<Colours>>> = {
    light: {
        background: '#f5f5f9',
        foreground: '#384551',
        card: '#ffffff',
        cardForeground: '#384551',
        popover: '#ffffff',
        popoverForeground: '#384551',
        primary: '#696cff',
        primaryForeground: '#ffffff',
        primaryHover: '#5f61e6',
        secondary: '#ebeef0',
        secondaryForeground: '#5d6a7a',
        muted: '#f2f3f5',
        mutedForeground: '#646e78',
        accent: '#f0f1f3',
        accentForeground: '#384551',
        destructive: '#ff3e1d',
        destructiveForeground: '#e6381a',
        success: '#4dae1a',
        warning: '#e69a00',
        info: '#03a8cc',
        border: '#e4e6e8',
        input: '#ced1d5',
        ring: '#696cff',
    },
    dark: {
        background: '#232333',
        foreground: '#d5d5e2',
        card: '#2b2c40',
        cardForeground: '#d5d5e2',
        popover: '#2b2c40',
        popoverForeground: '#d5d5e2',
        primary: '#696cff',
        primaryForeground: '#ffffff',
        primaryHover: '#5f61e6',
        secondary: '#393c51',
        secondaryForeground: '#b4bccb',
        muted: '#323349',
        mutedForeground: '#acacc0',
        accent: '#34354a',
        accentForeground: '#e6e6f1',
        destructive: '#ff3e1d',
        destructiveForeground: '#ff654a',
        success: '#71dd37',
        warning: '#ffab00',
        info: '#03c3ec',
        border: '#444559',
        input: '#595a6d',
        ring: '#696cff',
    },
};

/** Corner radius in dp: cards and inputs 8, smaller parts 6 and 4. */
export const radius = { sm: 4, md: 6, lg: 8, pill: 999 } as const;

/**
 * Shadows as CSS box-shadow strings, which React Native reads through its
 * boxShadow style (new architecture; ignored on Android before 9, where a
 * card keeps its border).
 */
export type Shadows = {
    card: string;
    popover: string;
    navbar: string;
    primary: string;
};

export const shadows: Readonly<Record<Scheme, Readonly<Shadows>>> = {
    light: {
        card: '0 3px 8px 0 rgba(34, 48, 62, 0.1)',
        popover: '0 4px 12px 0 rgba(34, 48, 62, 0.14)',
        navbar: '0 2px 6px 0 rgba(34, 48, 62, 0.08)',
        primary: '0 2px 4px 0 rgba(105, 108, 255, 0.4)',
    },
    dark: {
        card: '0 3px 8px 0 rgba(20, 20, 29, 0.22)',
        popover: '0 4px 12px 0 rgba(20, 20, 29, 0.24)',
        navbar: '0 2px 6px 0 rgba(20, 20, 29, 0.2)',
        primary: '0 2px 4px 0 rgba(105, 108, 255, 0.4)',
    },
};

/** Spacing in dp, on Tailwind's 4 dp scale. */
export const spacing = {
    xxs: 2,
    xs: 4,
    sm: 8,
    md: 12,
    lg: 16,
    xl: 24,
    xxl: 32,
} as const;

/** ADR 0025 section 1: touch targets and the primary button. */
export const sizes = {
    touch: 48,
    button: 52,
    rail: 80,
    tabBar: 64,
} as const;

/** Type sizes in sp (Public Sans), Sneat's scale. */
export const fontSizes = {
    xs: 12,
    sm: 13,
    md: 15,
    lg: 18,
    xl: 22,
    xxl: 28,
    display: 36,
} as const;

/**
 * Initials avatars and plain tiles (lib/tint.ts in the back office): one of
 * five Sneat colours at 16 percent behind the full colour as text.
 */
export const tintNames = [
    'primary',
    'success',
    'info',
    'warning',
    'destructive',
] as const;

export type TintName = (typeof tintNames)[number];

export type Tint = { background: string; foreground: string };

function tintsOf(c: Colours): Record<TintName, Tint> {
    // 0x29 = 16 percent of 255, rounded.
    const tint = (colour: string, text: string = colour): Tint => ({
        background: `${colour}29`,
        foreground: text,
    });

    return {
        primary: tint(c.primary),
        success: tint(c.success),
        info: tint(c.info),
        warning: tint(c.warning),
        destructive: tint(c.destructive, c.destructiveForeground),
    };
}

export const tints: Readonly<Record<Scheme, Readonly<Record<TintName, Tint>>>> =
    {
        light: tintsOf(colors.light),
        dark: tintsOf(colors.dark),
    };

/** The same id always gets the same tint, on every page and device. */
export function tintFor(id: string): TintName {
    let hash = 0;

    for (const char of id) {
        hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
    }

    return tintNames[hash % tintNames.length] ?? 'primary';
}

/** "Tendai Moyo" -> "TM", "rudo" -> "RU"; never empty. */
export function initials(name: string): string {
    const words = name.trim().split(/\s+/).filter(Boolean);

    if (words.length === 0) {
        return '?';
    }

    if (words.length === 1) {
        return Array.from(words[0] ?? '?')
            .slice(0, 2)
            .join('')
            .toUpperCase();
    }

    const first = Array.from(words[0] ?? '')[0] ?? '';
    const last = Array.from(words[words.length - 1] ?? '')[0] ?? '';

    return (first + last).toUpperCase();
}

/**
 * PRD-15, ADR 0020: product tile colours, the Tailwind shades the back
 * office's tile picker uses (tileShades), as hex for React Native, with
 * white text in both themes.
 */
export const tileShades = {
    slate: 'slate-500',
    red: 'red-500',
    orange: 'orange-500',
    amber: 'amber-500',
    yellow: 'yellow-400',
    lime: 'lime-500',
    green: 'green-600',
    teal: 'teal-500',
    sky: 'sky-500',
    blue: 'blue-600',
    violet: 'violet-500',
    pink: 'pink-500',
} as const;

export type TileColour = keyof typeof tileShades;

export const tileColours: Readonly<Record<TileColour, string>> = {
    slate: '#64748b',
    red: '#ef4444',
    orange: '#f97316',
    amber: '#f59e0b',
    yellow: '#facc15',
    lime: '#84cc16',
    green: '#16a34a',
    teal: '#14b8a6',
    sky: '#0ea5e9',
    blue: '#2563eb',
    violet: '#8b5cf6',
    pink: '#ec4899',
};
