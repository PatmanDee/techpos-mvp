/**
 * ADR 0025 section 1: layout follows the window width, not the device, so
 * a phone in landscape, a foldable or a split screen all work.
 */
export type WidthClass = 'compact' | 'medium' | 'expanded';

export function widthClass(width: number): WidthClass {
    if (width >= 840) {
        return 'expanded';
    }

    return width >= 600 ? 'medium' : 'compact';
}

/** The cart pane beside the grid: none on phones, 320 dp, then 360 dp. */
export function cartPaneWidth(width: number): number {
    const size = widthClass(width);

    return size === 'compact' ? 0 : size === 'medium' ? 320 : 360;
}

/** Product tiles: 2 columns on a 360 dp phone, 3 at 480 dp, more as width allows. */
export function tileColumns(gridWidth: number): number {
    return Math.max(2, Math.floor(gridWidth / 150));
}

/**
 * Payment method tiles on Pay (ADR 0025 slice 4): 2 columns on a 360 dp
 * phone, 4 where four 88 dp tiles and their gaps fit. Never 3, which would
 * leave the fourth default method alone on a row. They wrap; nothing scrolls
 * sideways.
 */
export function methodColumns(gridWidth: number): number {
    return gridWidth >= 4 * 88 + 3 * 8 ? 4 : 2;
}

/** Pay's side pane: none on phones, 380 dp, then 472 dp so four method tiles fit. */
export function payPaneWidth(width: number): number {
    const size = widthClass(width);

    return size === 'compact' ? 0 : size === 'medium' ? 380 : 472;
}
