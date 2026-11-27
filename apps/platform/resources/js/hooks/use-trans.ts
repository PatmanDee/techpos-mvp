import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';

/**
 * Translations from lang/<locale>/*.php, shared by the server (ADR 0014).
 * Keys are `group.path.to.string`, e.g. t('backoffice.nav.dashboard').
 * Placeholders follow Laravel: ':name', ':Name' (first letter upper case)
 * and ':NAME' (all upper case). A missing key shows the key itself, and a
 * Pest test fails the build when a key used here has no English string.
 */
export type Replacements = Record<string, string | number>;

type TranslationTree = { [key: string]: string | TranslationTree };

function lookup(tree: TranslationTree, key: string): string | null {
    let node: string | TranslationTree | undefined = tree;

    for (const part of key.split('.')) {
        if (node === undefined || typeof node === 'string') {
            return null;
        }

        node = node[part];
    }

    return typeof node === 'string' ? node : null;
}

/**
 * Laravel's trans_choice forms, chosen by `count`: "{0} None|{1} One|[2,*]
 * :count of them", or plain "one|many".
 */
function choose(line: string, count: number): string {
    const parts = line.split('|');

    for (const part of parts) {
        const exact = /^\{(\d+)\}\s*/.exec(part);

        if (exact && Number(exact[1]) === count) {
            return part.slice(exact[0].length);
        }

        const range = /^\[(\d+|\*),\s*(\d+|\*)\]\s*/.exec(part);

        if (
            range &&
            (range[1] === '*' || count >= Number(range[1])) &&
            (range[2] === '*' || count <= Number(range[2]))
        ) {
            return part.slice(range[0].length);
        }
    }

    return count === 1 ? parts[0] : (parts[1] ?? parts[0]);
}

export function translate(
    tree: TranslationTree,
    key: string,
    replace: Replacements = {},
): string {
    let line = lookup(tree, key) ?? key;

    if (line.includes('|') && typeof replace.count === 'number') {
        line = choose(line, replace.count);
    }

    // Longest names first, so ':count' never eats part of ':counter'.
    const names = Object.keys(replace).sort((a, b) => b.length - a.length);

    for (const name of names) {
        const value = String(replace[name]);

        line = line
            .replaceAll(`:${name.toUpperCase()}`, value.toUpperCase())
            .replaceAll(
                `:${name.charAt(0).toUpperCase()}${name.slice(1)}`,
                value.charAt(0).toUpperCase() + value.slice(1),
            )
            .replaceAll(`:${name}`, value);
    }

    return line;
}

export function useTrans(): {
    t: (key: string, replace?: Replacements) => string;
} {
    const { translations } = usePage().props;

    const t = useCallback(
        (key: string, replace: Replacements = {}) =>
            translate(translations as TranslationTree, key, replace),
        [translations],
    );

    return { t };
}
