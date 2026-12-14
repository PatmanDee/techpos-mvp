import { describe, expect, it } from 'vite-plus/test';
import type { CustomerRow } from '../src/customers/customers';
import { walletCustomerChoices } from '../src/wallet/picker';

/*
| WAL-03, ADR 0032 part 3: a refund to the wallet on a sale with no
| customer asks "Whose store credit?". The picker searches like the
| customer sheet, offers each customer once, by the one who survived any
| merge, with the number masked.
*/

function row(over: Partial<CustomerRow> & { id: string }): CustomerRow {
    return {
        name: 'Rudo Chikwanha',
        phone: '+263772123456',
        tin: null,
        vat_number: null,
        customer_group_id: null,
        price_level_id: null,
        consents_details: 1,
        consents_messages: 1,
        merged_into_id: null,
        archived_at: null,
        ...over,
    };
}

describe('walletCustomerChoices', () => {
    const rows = [
        row({ id: 'a', name: 'Rudo Chikwanha', phone: '+263772123456' }),
        row({ id: 'b', name: 'Rudo Moyo', phone: '+263712000111' }),
        row({ id: 'c', name: 'Tendai Ncube', phone: '+263733999888' }),
        row({ id: 'd', name: 'Rudo Old', merged_into_id: 'a' }),
        row({ id: 'e', name: 'Rudo Gone', archived_at: '2026-12-01' }),
    ];

    it('offers nothing until something is typed', () => {
        expect(walletCustomerChoices(rows, '  ')).toEqual([]);
    });

    it('finds by name, masks the number and skips merged and archived', () => {
        expect(walletCustomerChoices(rows, 'rudo')).toEqual([
            { id: 'a', name: 'Rudo Chikwanha', phone: '+••••••••3456' },
            { id: 'b', name: 'Rudo Moyo', phone: '+••••••••0111' },
        ]);
    });

    it('finds by the local number', () => {
        expect(walletCustomerChoices(rows, '0733')).toEqual([
            { id: 'c', name: 'Tendai Ncube', phone: '+••••••••9888' },
        ]);
    });

    it('offers at most the limit', () => {
        expect(walletCustomerChoices(rows, 'rudo', 1)).toHaveLength(1);
    });

    it('chooses the customer who survived a merge, once', () => {
        const chain = [
            row({ id: 'root', name: 'Farai A' }),
            row({ id: 'child', name: 'Farai B', merged_into_id: 'root' }),
        ];

        // A merged row is never offered; the root is, once.
        expect(walletCustomerChoices(chain, 'farai').map((c) => c.id)).toEqual([
            'root',
        ]);
    });
});
