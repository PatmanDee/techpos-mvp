import {
    maskPhone,
    rootOf,
    searchCustomers,
    type CustomerRow,
} from '../customers/customers';

/** One customer the "Whose store credit?" picker offers. */
export type WalletChoice = { id: string; name: string; phone: string };

/**
 * WAL-03 (ADR 0032 part 3): the customers a refund to the wallet may go
 * to when the sale had none. Searched like the customer sheet
 * (searchCustomers); each offered once, by the customer who survived any
 * merge, with the number masked. Pure, so tested on Node.
 */
export function walletCustomerChoices(
    rows: readonly CustomerRow[],
    query: string,
    limit = 8,
): WalletChoice[] {
    const seen = new Set<string>();
    const choices: WalletChoice[] = [];

    for (const match of searchCustomers(rows, query, limit)) {
        const root = rootOf(match, rows);

        if (!seen.has(root.id)) {
            seen.add(root.id);
            choices.push({
                id: root.id,
                name: root.name,
                phone: maskPhone(root.phone),
            });
        }
    }

    return choices;
}
