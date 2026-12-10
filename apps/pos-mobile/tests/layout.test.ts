import { expect, it } from 'vite-plus/test';
import {
    cartPaneWidth,
    methodColumns,
    payPaneWidth,
    tileColumns,
    widthClass,
} from '../src/layout';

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

// ADR 0025 slice 4: payment method tiles wrap, never scroll sideways. Two
// columns on a 360 dp phone, four where there is room; never three, which
// would leave the fourth default method alone on a row.
it.each([
    [296, 2], // 360 dp phone: 360 - 2 x 16 page - 2 x 16 card
    [280, 2],
    [375, 2],
    [376, 4],
    [408, 4], // the Pay side pane on a tablet: 472 - 64
    [700, 4],
])('a %i dp method grid has %i columns', (width, columns) => {
    expect(methodColumns(width)).toBe(columns);
});

it.each([
    [360, 0],
    [600, 380],
    [839, 380],
    [840, 472],
    [1280, 472],
])('at %i dp the Pay side pane is %i dp', (width, pane) => {
    expect(payPaneWidth(width)).toBe(pane);
});
