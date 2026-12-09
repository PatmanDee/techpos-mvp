import { en } from './en';

/**
 * Every user-facing string goes through t() (CLAUDE.md, ADR 0025 section 8).
 */
export type MessageKey = keyof typeof en;

export function t(
    key: MessageKey,
    replace: Record<string, string | number> = {},
): string {
    return Object.entries(replace).reduce<string>(
        (text, [name, value]) => text.replaceAll(`{${name}}`, String(value)),
        en[key],
    );
}

/** A count in words: "1 item" or "3 items". */
export function plural(
    one: MessageKey,
    many: MessageKey,
    count: number,
): string {
    return count === 1 ? t(one) : t(many, { count });
}
