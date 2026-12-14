/**
 * The one map from a payment method to what is drawn for it (ADR 0025 slice
 * 4): a brand logo PNG that ships with the app, or a lucide icon. Used by
 * the Pay tiles, the tender lines and the Sales rows. Pure, so it is tested
 * on Node; `components/MethodIcon.tsx` draws it.
 *
 * No brand mark is drawn or copied. To show a brand's own logo (for example
 * Visa or Mastercard on Card), add `assets/methods/<name>.png` with @2x and
 * @3x copies about 96 dp wide, add the name to METHOD_IMAGES, and add its
 * `require` to `components/method-images.ts` (TypeScript asks for it).
 */
export const METHOD_IMAGES = ['ecocash'] as const;

export type MethodImage = (typeof METHOD_IMAGES)[number];

export type MethodIconName =
    | 'banknote'
    | 'credit-card'
    | 'landmark'
    | 'smartphone'
    | 'book-user'
    | 'wallet'
    | 'arrow-left-right'
    | 'circle-dollar-sign';

export type MethodLogo = { image: string } | { icon: MethodIconName };

/** Each built-in method: the brand image it may have, and its icon. */
const LOGOS: Readonly<
    Record<string, { image?: string; icon: MethodIconName }>
> = {
    cash: { icon: 'banknote' },
    ecocash: { image: 'ecocash', icon: 'smartphone' },
    card: { image: 'card', icon: 'credit-card' },
    bank_transfer: { icon: 'landmark' },
    onemoney: { image: 'onemoney', icon: 'smartphone' },
    account: { icon: 'book-user' },
    store_credit: { icon: 'wallet' },
    // RET-04: credit from goods returned in an exchange.
    exchange: { icon: 'arrow-left-right' },
};

/** The business's own methods (and anything unknown) get a generic payment icon. */
const OTHER: MethodIconName = 'circle-dollar-sign';

export function methodLogo(
    key: string | null,
    available: ReadonlySet<string> = new Set(METHOD_IMAGES),
): MethodLogo {
    const logo = key === null ? undefined : LOGOS[key];

    if (logo === undefined) {
        return { icon: OTHER };
    }

    return logo.image !== undefined && available.has(logo.image)
        ? { image: logo.image }
        : { icon: logo.icon };
}
