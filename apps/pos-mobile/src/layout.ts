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
