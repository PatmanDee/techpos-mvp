/**
 * Sent on every API call (ADR 0007). Keep in step with app.json.
 */
export const APP_PLATFORM = 'android';
export const APP_VERSION = '0.1.0';

/**
 * Where Register starts before a till has used an address: EXPO_PUBLIC_API_URL
 * (.env.example), or in development this PC as the emulator sees it.
 */
const configured = process.env.EXPO_PUBLIC_API_URL ?? '';

export const DEFAULT_API_URL =
    configured !== ''
        ? configured
        : typeof __DEV__ !== 'undefined' && __DEV__
          ? 'http://10.0.2.2:8000'
          : '';

/** Until the businesses stream has arrived on a new till. */
export const FALLBACK_BASE_CURRENCY = 'USD';
