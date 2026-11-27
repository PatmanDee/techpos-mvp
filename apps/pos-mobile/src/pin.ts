import { pbkdf2 } from 'react-native-quick-crypto';

/**
 * Checks a PIN against the salted hash synced from the server (ADR 0005,
 * ADR 0010): pbkdf2_sha256$<iterations>$<salt base64>$<hash base64>, made
 * by App\Domain\Identity\Pins\PinHasher. Native PBKDF2, so a cheap phone
 * stays near the 300 ms target; the spike measures it.
 */
export async function verifyPin(pin: string, stored: string): Promise<boolean> {
    const parts = stored.split('$');

    if (
        parts.length !== 4 ||
        parts[0] !== 'pbkdf2_sha256' ||
        !/^\d+$/.test(parts[1] ?? '')
    ) {
        return false;
    }

    const iterations = Number(parts[1]);
    const salt = fromBase64(parts[2] ?? '');
    const expected = fromBase64(parts[3] ?? '');

    if (iterations < 1 || salt.length === 0 || expected.length === 0) {
        return false;
    }

    const actual = await new Promise<Uint8Array>((resolve, reject) => {
        pbkdf2(
            pin,
            salt,
            iterations,
            expected.length,
            'sha256',
            (error, key) => {
                if (error !== null || key === undefined) {
                    reject(error ?? new Error('PBKDF2 failed.'));
                } else {
                    resolve(new Uint8Array(key));
                }
            },
        );
    });

    return constantTimeEqual(actual, expected);
}

function constantTimeEqual(a: Uint8Array, b: Uint8Array): boolean {
    if (a.length !== b.length) {
        return false;
    }

    let difference = 0;

    for (let i = 0; i < a.length; i++) {
        difference |= (a[i] ?? 0) ^ (b[i] ?? 0);
    }

    return difference === 0;
}

const ALPHABET =
    'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

function fromBase64(text: string): Uint8Array {
    const clean = text.replace(/=+$/, '');
    const bytes: number[] = [];
    let buffer = 0;
    let bits = 0;

    for (const char of clean) {
        const value = ALPHABET.indexOf(char);

        if (value < 0) {
            return new Uint8Array();
        }

        buffer = (buffer << 6) | value;
        bits += 6;

        if (bits >= 8) {
            bits -= 8;
            bytes.push((buffer >> bits) & 0xff);
        }
    }

    return new Uint8Array(bytes);
}
