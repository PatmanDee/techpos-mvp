/**
 * Sent on every API call (ADR 0007). Keep in step with app.json.
 */
export const APP_PLATFORM = 'android';
export const APP_VERSION = '0.1.0';

/**
 * Spike defaults until the catalogue and shop rates arrive (Stage 3,
 * ADR 0013): rates per 1 USD, and the smallest cash handled in each
 * currency, in minor units.
 */
export const BASE_CURRENCY = 'USD';
export const DEFAULT_RATES: Record<string, string> = { ZWG: '40', ZAR: '20' };
export const CASH_DENOMINATIONS: Record<string, number> = {
    USD: 100,
    ZWG: 100,
    ZAR: 100,
};
export const DEFAULT_TAX = { code: 'standard', rate: '15.5' } as const;
