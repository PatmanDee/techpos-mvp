import { format, minus, zero } from '@pos/core';
import { useMemo, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { t } from '../i18n';
import { saveVoid } from '../refund/save';
import { voidPayback } from '../refund/refund';
import { spacing } from '../theme';
import { methodName } from '../till/payments';
import { mayApproveVoid } from '../till/rights';
import { useTill } from '../till/TillProvider';
import { Button, ErrorText, Field, Text } from '../ui';
import { ApprovalStep } from './ApprovalStep';
import { Sheet } from './Sheet';

/**
 * RET-06 (ADR 0026): voiding a sale on the till that made it, the same
 * day. Always approved with a manager's PIN, offline. Writes a void record;
 * the sale is never changed (ADR 0004). The server reverses its stock and
 * cash.
 */
export function VoidSheet({
    saleId,
    receiptNumber,
    onClose,
}: {
    saleId: string;
    receiptNumber: string;
    onClose: () => void;
}) {
    const { db, session, cashier } = useApp();
    const { approvers } = useTill();
    const [reason, setReason] = useState('');
    const [approving, setApproving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const tenders = useRows<{
        kind: string;
        method: string;
        method_name: string | null;
        currency: string;
        amount_minor: number;
    }>(
        db,
        `SELECT t.kind, t.method, m.name AS method_name, t.currency, t.amount_minor
         FROM sale_tenders t LEFT JOIN payment_methods m ON m.id = t.payment_method_id
         WHERE t.sale_id = ? ORDER BY t.position`,
        [saleId],
    );
    const change = useRows<{
        kind: string;
        currency: string;
        amount_minor: number;
    }>(
        db,
        'SELECT kind, currency, amount_minor FROM sale_change_parts WHERE sale_id = ? ORDER BY position',
        [saleId],
    );
    const payback = useMemo(
        () => voidPayback(tenders, change),
        [tenders, change],
    );

    const approved = async (membershipId: string): Promise<void> => {
        if (session === null || cashier === null) {
            return;
        }

        try {
            await saveVoid(
                db,
                session,
                cashier.membershipId,
                saleId,
                membershipId,
                reason.trim() === '' ? null : reason.trim().slice(0, 255),
            );
            onClose();
        } catch (e) {
            setApproving(false);
            setError(e instanceof Error ? e.message : String(e));
        }
    };

    if (approving) {
        return (
            <Sheet visible title={t('approve.title')} onClose={onClose}>
                <ApprovalStep
                    reason={t('void.approval', { receipt: receiptNumber })}
                    approvers={approvers.filter((a) =>
                        mayApproveVoid(a.rights),
                    )}
                    onApproved={(id) => void approved(id)}
                    onCancel={() => setApproving(false)}
                />
            </Sheet>
        );
    }

    return (
        <Sheet
            visible
            title={t('void.title', { receipt: receiptNumber })}
            onClose={onClose}
            footer={
                <Button
                    label={t('void.confirm')}
                    onPress={() => setApproving(true)}
                    style={styles.flex}
                />
            }
        >
            <Text>{t('void.explain')}</Text>
            <View style={styles.list}>
                {payback.cash.map((amount) => (
                    <Text key={amount.currency} variant="label">
                        {amount.minor > 0
                            ? t('void.cash', { amount: format(amount) })
                            : t('void.takeBack', {
                                  amount: format(
                                      minus(zero(amount.currency), amount),
                                  ),
                              })}
                    </Text>
                ))}
                {payback.electronic.map((part, i) => (
                    <Text key={i} variant="label">
                        {t('void.electronic', {
                            method: methodName(
                                part.method === 'custom' ? null : part.method,
                                part.method_name,
                            ),
                            amount: format(part.amount),
                        })}
                    </Text>
                ))}
            </View>
            <Field
                label={t('void.reason')}
                value={reason}
                onChangeText={setReason}
                maxLength={255}
            />
            <ErrorText message={error} />
        </Sheet>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    list: { gap: spacing.xs, paddingVertical: spacing.sm },
});
