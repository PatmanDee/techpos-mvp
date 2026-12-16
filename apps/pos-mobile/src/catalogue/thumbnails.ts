import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useMemo, useState } from 'react';
import { APP_PLATFORM, APP_VERSION } from '../config';
import { useRows } from '../db/hooks';
import type { Session } from '../session';
import {
    firstImages,
    isWebp,
    planThumbs,
    thumbPath,
    type ImageRow,
} from './thumbs';

type FileSystem = typeof import('expo-file-system');

let loading: Promise<FileSystem | null> | null = null;

/** Loaded lazily; a failure leaves every tile plain, never breaks Sell. */
function fileSystem(): Promise<FileSystem | null> {
    loading ??= import('expo-file-system').catch(() => null);

    return loading;
}

/** DEV-02: a till signed out of its business keeps none of its pictures. */
export async function clearThumbnails(): Promise<void> {
    const fs = await fileSystem();

    if (fs === null) {
        return;
    }

    const dir = new fs.Directory(fs.Paths.document, 'thumbs');

    if (dir.exists) {
        dir.delete();
    }
}

/**
 * PRD-15 (ADR 0025 slice 7): product id to the local file of its tile
 * image. Files live in the app's own documents folder (not the gallery),
 * one per image version. Missing ones download while the till is online,
 * one at a time so selling stays smooth; files no tile needs are removed.
 * Offline, or before a file arrives, the tile stays as it always was.
 */
export function useThumbnails(
    db: PowerSyncDatabase,
    session: Session | null,
    online: boolean,
): ReadonlyMap<string, string> {
    const rows = useRows<ImageRow>(
        db,
        `SELECT i.id, i.product_id, i.position, i.updated_at FROM product_images i
         JOIN products p ON p.id = i.product_id
         WHERE p.tile_image = 1 AND p.available_for_sale = 1`,
        [],
        2000,
    );
    const wanted = useMemo(() => firstImages(rows), [rows]);
    const [uris, setUris] = useState<ReadonlyMap<string, string>>(
        () => new Map(),
    );

    useEffect(() => {
        let cancelled = false;

        void (async () => {
            const fs = await fileSystem();

            if (fs === null || cancelled) {
                return;
            }

            const dir = new fs.Directory(fs.Paths.document, 'thumbs');

            if (!dir.exists) {
                dir.create({ intermediates: true, idempotent: true });
            }

            const have = dir
                .list()
                .filter((entry) => entry instanceof fs.File)
                .map((file) => file.name);
            const plan = planThumbs(wanted, have);

            for (const name of plan.remove) {
                try {
                    new fs.File(dir, name).delete();
                } catch {
                    // Removed already, or in use; the next pass tries again.
                }
            }

            const ready = new Map<string, string>();

            for (const [productId, name] of plan.ready) {
                ready.set(productId, new fs.File(dir, name).uri);
            }

            setUris(ready);

            if (!online || session === null) {
                return;
            }

            for (const thumb of plan.download) {
                if (cancelled) {
                    return;
                }

                const part = new fs.File(dir, `${thumb.file}.part`);

                try {
                    await fs.File.downloadFileAsync(
                        `${session.apiUrl.replace(/\/+$/, '')}${thumbPath(thumb.imageId)}`,
                        part,
                        {
                            idempotent: true,
                            headers: {
                                Accept: 'image/webp',
                                Authorization: `Bearer ${session.token}`,
                                'X-App-Platform': APP_PLATFORM,
                                'X-App-Version': APP_VERSION,
                            },
                        },
                    );

                    const handle = part.open();
                    const head = handle.readBytesSync(12);
                    handle.close();

                    if (!isWebp(head)) {
                        part.delete();
                        continue;
                    }

                    const file = new fs.File(dir, thumb.file);
                    await part.move(file);

                    if (!cancelled) {
                        setUris((prev) =>
                            new Map(prev).set(thumb.productId, file.uri),
                        );
                    }
                } catch {
                    // Offline, refused or interrupted: the tile stays plain
                    // and the next pass (sync, start) tries again.
                    try {
                        if (part.exists) {
                            part.delete();
                        }
                    } catch {
                        // Nothing more to do.
                    }
                }
            }
        })().catch(() => undefined);

        return () => {
            cancelled = true;
        };
    }, [wanted, online, session]);

    return uris;
}
