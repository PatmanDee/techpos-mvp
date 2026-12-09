import { expect, it } from 'vite-plus/test';
import { cartPaneWidth, tileColumns, widthClass } from '../src/layout';

// ADR 0025 section 1.
it.each([
    [360, 'compact', 0],
    [599, 'compact', 0],
    [600, 'medium', 320],
    [839, 'medium', 320],
    [840, 'expanded', 360],
    [1280, 'expanded', 360],
] as const)('%i dp is %s with a %i dp cart pane', (width, size, pane) => {
    expect(widthClass(width)).toBe(size);
    expect(cartPaneWidth(width)).toBe(pane);
});

it.each([
    [336, 2],
    [456, 3],
    [600, 4],
    [280, 2],
])('a %i dp grid has %i columns', (width, columns) => {
    expect(tileColumns(width)).toBe(columns);
});
