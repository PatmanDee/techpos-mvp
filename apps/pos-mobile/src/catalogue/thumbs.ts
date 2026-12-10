/**
 * PRD-15, ADR 0020, ADR 0025 slice 7: Sell tile thumbnails. The till syncs
 * which images exist (product_images); each tile's first image is fetched
 * once from the device API and kept in the app's own files, so it shows
 * offline. Pure, so it is tested on Node.
 */
export type ImageRow = {
    id: string;
    product_id: string;
    position: number;
    updated_at: string | null;
};

export type WantedThumb = { productId: string; imageId: string; file: string };

/** Ids and versions keep only letters, digits and dashes in a file name. */
function safe(text: string, allowed: RegExp): string {
    return text.replace(allowed, '');
}

/** The file for one version of an image: a changed image is a new file. */
export function thumbName(imageId: string, updatedAt: string | null): string {
    return `${safe(imageId, /[^A-Za-z0-9-]/g).replace(/^-+/, '')}-${safe(updatedAt ?? '', /\D/g)}.webp`;
}

/** The device API route for a thumbnail (ThumbnailController). */
export function thumbPath(imageId: string): string {
    return `/api/v1/catalogue/images/${encodeURIComponent(imageId)}/thumb`;
}

/** Each product's first image: lowest position, the id breaking a tie. */
export function firstImages(rows: readonly ImageRow[]): WantedThumb[] {
    const first = new Map<string, ImageRow>();

    for (const row of rows) {
        const best = first.get(row.product_id);

        if (
            best === undefined ||
            row.position < best.position ||
            (row.position === best.position && row.id < best.id)
        ) {
            first.set(row.product_id, row);
        }
    }

    return [...first.values()]
        .sort((a, b) => (a.product_id < b.product_id ? -1 : 1))
        .map((row) => ({
            productId: row.product_id,
            imageId: row.id,
            file: thumbName(row.id, row.updated_at),
        }));
}

export type ThumbPlan = {
    /** Product id to the file already on the phone. */
    ready: Map<string, string>;
    download: WantedThumb[];
    /** Files no tile needs any more, including half-finished downloads. */
    remove: string[];
};

export function planThumbs(
    wanted: readonly WantedThumb[],
    have: readonly string[],
): ThumbPlan {
    const present = new Set(have);
    const needed = new Set(wanted.map((w) => w.file));
    const ready = new Map<string, string>();
    const download: WantedThumb[] = [];

    for (const w of wanted) {
        if (present.has(w.file)) {
            ready.set(w.productId, w.file);
        } else {
            download.push(w);
        }
    }

    return {
        ready,
        download,
        remove: [...new Set(have)].filter((name) => !needed.has(name)),
    };
}

/**
 * A WebP file starts "RIFF", four size bytes, "WEBP". Anything else (an
 * error page saved by mistake) is thrown away, and the tile stays plain.
 */
export function isWebp(bytes: Uint8Array): boolean {
    const text = (from: number, to: number) =>
        String.fromCharCode(...bytes.slice(from, to));

    return (
        bytes.length >= 12 && text(0, 4) === 'RIFF' && text(8, 12) === 'WEBP'
    );
}
