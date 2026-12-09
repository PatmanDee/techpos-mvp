import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vite-plus/test';
import {
    colors,
    radius,
    shadows,
    tileColours,
    tileShades,
    tintNames,
    tintFor,
    tints,
} from '../src';

/*
| ADR 0025 section 3: the till and the back office share one look. These
| tests fail when apps/platform/resources/css/app.css (ADR 0024) or
| lib/tint.ts change without the tokens, or the other way round.
*/

// Loaded at run time so this package's compiler settings do not apply to
// the back office's file.
const backOfficeTintPath = new URL(
    '../../../apps/platform/resources/js/lib/tint.ts',
    import.meta.url,
).href;
const { tintFor: backOfficeTint } = (await import(backOfficeTintPath)) as {
    tintFor: (id: string) => string;
};

const css = readFileSync(
    fileURLToPath(
        new URL(
            '../../../apps/platform/resources/css/app.css',
            import.meta.url,
        ),
    ),
    'utf8',
);

/** The custom properties in one block of app.css, e.g. ":root" or ".dark". */
function variables(selector: string): Record<string, string> {
    const start = css.indexOf(`\n${selector} {`);
    const body = css.slice(start, css.indexOf('}', start));
    const found: Record<string, string> = {};

    for (const match of body.matchAll(/--([a-z0-9-]+):\s*([^;]+);/g)) {
        found[match[1] ?? ''] = (match[2] ?? '').trim();
    }

    return found;
}

function kebab(name: string): string {
    return name.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`);
}

/** "rgb(34 48 62 / 0.1)" -> "rgba(34, 48, 62, 0.1)", which React Native reads. */
function nativeShadow(value: string): string {
    return value.replace(
        /rgb\((\d+) (\d+) (\d+) \/ ([\d.]+)\)/,
        'rgba($1, $2, $3, $4)',
    );
}

describe.each([
    ['light', ':root'],
    ['dark', '.dark'],
] as const)('the %s theme', (scheme, selector) => {
    const fromCss = variables(selector);

    it('has every colour app.css has, with the same value', () => {
        for (const [name, value] of Object.entries(colors[scheme])) {
            expect([kebab(name), value]).toEqual([
                kebab(name),
                fromCss[kebab(name)],
            ]);
        }
    });

    it('leaves out no colour of app.css', () => {
        const cssColours = Object.entries(fromCss)
            .filter(([, value]) => value.startsWith('#'))
            .map(([name]) => name)
            .filter((name) => !name.startsWith('chart-'))
            .filter((name) => !name.startsWith('sidebar'));

        expect(Object.keys(colors[scheme]).map(kebab).sort()).toEqual(
            cssColours.sort(),
        );
    });

    it('has the same shadows', () => {
        expect(shadows[scheme]).toEqual({
            card: nativeShadow(fromCss['card-shadow'] ?? ''),
            popover: nativeShadow(fromCss['popover-shadow'] ?? ''),
            navbar: nativeShadow(fromCss['navbar-shadow'] ?? ''),
            primary: nativeShadow(fromCss['primary-shadow'] ?? ''),
        });
    });
});

it('has the same radius as app.css (rem at 16 px)', () => {
    const rem = Number(
        /^([\d.]+)rem$/.exec(variables(':root').radius ?? '')?.[1],
    );

    expect(radius.lg).toBe(rem * 16);
    expect(radius.md).toBe(rem * 16 - 2);
    expect(radius.sm).toBe(rem * 16 - 4);
});

describe('initials tints', () => {
    const ids = [
        '0193a6f2-0000-7000-8000-000000000001',
        '0193a6f2-0000-7000-8000-000000000002',
        '0193a6f2-0000-7000-8000-000000000003',
        '0193a6f2-0000-7000-8000-00000000000a',
        'abc',
        '',
    ];

    it('gives every id the tint the back office gives it', () => {
        for (const id of ids) {
            const classes = backOfficeTint(id);
            const name = /^bg-([a-z]+)\//.exec(classes)?.[1];

            expect(name).toBe(tintFor(id));
        }
    });

    it('uses the five Sneat colours at 16 percent behind the full colour', () => {
        expect(tintNames).toEqual([
            'primary',
            'success',
            'info',
            'warning',
            'destructive',
        ]);
        expect(tints.light.primary).toEqual({
            background: '#696cff29',
            foreground: '#696cff',
        });
        expect(tints.light.destructive.foreground).toBe(
            colors.light.destructiveForeground,
        );
        expect(tints.dark.success).toEqual({
            background: '#71dd3729',
            foreground: '#71dd37',
        });
    });
});

it("has the back office's tile colours, in its order", () => {
    const picker = readFileSync(
        fileURLToPath(
            new URL(
                '../../../apps/platform/resources/js/components/products/tile-picker.tsx',
                import.meta.url,
            ),
        ),
        'utf8',
    );
    const shades = Object.fromEntries(
        [...picker.matchAll(/^\s+([a-z]+): 'bg-([a-z]+-\d+)',$/gm)].map((m) => [
            m[1],
            m[2],
        ]),
    );

    expect(tileShades).toEqual(shades);
    expect(Object.keys(tileColours)).toEqual(Object.keys(shades));
});
