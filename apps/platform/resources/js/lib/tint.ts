/** Sneat's tinted colours for avatars and tiles without a picture. */
const TINTS = [
    'bg-primary/16 text-primary',
    'bg-success/16 text-success',
    'bg-info/16 text-info',
    'bg-warning/16 text-warning',
    'bg-destructive/16 text-destructive-foreground',
];

/** The same id always gets the same tint, on every page and device. */
export function tintFor(id: string): string {
    let hash = 0;

    for (const char of id) {
        hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
    }

    return TINTS[hash % TINTS.length];
}
