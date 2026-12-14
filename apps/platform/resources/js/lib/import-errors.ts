/**
 * CRD-07, ADR 0033 part 10: the row errors the server names `rows.<line>`,
 * in row order, to list together.
 */
export function rowErrors(errors: Record<string, string>): string[] {
    return Object.entries(errors)
        .filter(([key]) => key.startsWith('rows.'))
        .sort(([a], [b]) => Number(a.slice(5)) - Number(b.slice(5)))
        .map(([, message]) => message);
}
