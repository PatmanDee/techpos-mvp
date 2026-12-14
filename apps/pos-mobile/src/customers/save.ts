import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';

/** CUS-02: the version of the words read out (CustomerConsent::WORDING). */
export const CONSENT_WORDING = 'v1';

/**
 * CUS-01, CUS-02 (ADR 0031): a customer added at the till and the two
 * consents read out, in one local transaction, so it works offline and
 * uploads before any sale that names them. The till only adds; edits
 * happen in the back office. A second till that added the same number
 * first keeps it: the server stores this one merged into that customer
 * and flags it duplicate_phone.
 */
export async function saveCustomer(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    customer: {
        name: string;
        phone: string;
        tin: string | null;
        vat_number: string | null;
    },
    messages: boolean,
): Promise<string> {
    const id = uuidv7();
    const at = new Date().toISOString();
    const businessId = session.device.business_id;

    await db.writeTransaction(async (tx) => {
        await tx.execute(
            `INSERT INTO customers (id, business_id, name, phone, tin, vat_number, customer_group_id,
                price_level_id, consents_details, consents_messages, merged_into_id, archived_at,
                device_created_at, created_by_membership_id)
             VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, 1, ?, NULL, NULL, ?, ?)`,
            [
                id,
                businessId,
                customer.name,
                customer.phone,
                customer.tin,
                customer.vat_number,
                messages ? 1 : 0,
                at,
                membershipId,
            ],
        );

        for (const [purpose, granted] of [
            ['details', true],
            ['messages', messages],
        ] as const) {
            await tx.execute(
                `INSERT INTO customer_consents (id, business_id, customer_id, purpose, granted, wording, membership_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)`,
                [
                    uuidv7(),
                    businessId,
                    id,
                    purpose,
                    granted ? 1 : 0,
                    CONSENT_WORDING,
                    membershipId,
                ],
            );
        }
    });

    return id;
}
