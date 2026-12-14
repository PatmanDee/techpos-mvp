import { format } from '@pos/core';
import { useState } from 'react';
import { StyleSheet } from 'react-native';
import { useApp } from '../app-state';
import { t } from '../i18n';
import { deleteTicket } from '../tickets/save';
import {
    deleteNeedsApproval,
    ticketTitle,
    type TicketState,
} from '../tickets/tickets';
import { mayApproveVoid } from '../till/rights';
import { useTill } from '../till/TillProvider';
import { Button, ErrorText, Field, Text } from '../ui';
import { ApprovalStep } from './ApprovalStep';
import { Sheet } from './Sheet';

/**
 * LPV-01, EMP-05 (ADR 0030): deleting an open ticket. The cashier who saved
 * it may delete it alone within ten minutes, and anyone may delete an empty
 * one. Otherwise it needs a reason and someone who may void: the cashier,
 * or a manager's PIN. The server audits every deletion.
 */
export function DeleteTicketSheet({
    ticket,
    onClose,
    onDeleted,
}: {
    ticket: TicketState;
    onClose: () => void;
    onDeleted: () => void;
}) {
    const { db, session, cashier } = useApp();
    const { rights, approvers } = useTill();
    const [reason, setReason] = useState('');
    const [approving, setApproving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const title = ticketTitle(ticket);
    const needs =
        cashier === null ||
        deleteNeedsApproval(ticket, cashier.membershipId, new Date());
    const mayAlone = !needs || rights.permissions.has('sales.void');

    const remove = async (approvedBy: string | null): Promise<void> => {
        if (session === null || cashier === null) {
            return;
        }

        try {
            await deleteTicket(
                db,
                session,
                cashier.membershipId,
                ticket.id,
                reason.trim() === '' ? null : reason,
                approvedBy,
            );
            onDeleted();
        } catch (e) {
            setApproving(false);
            setError(e instanceof Error ? e.message : String(e));
        }
    };

    const confirm = (): void => {
        if (needs && reason.trim() === '') {
            setError(t('tickets.deleteReasonNeeded'));

            return;
        }

        if (mayAlone) {
            void remove(null);
        } else {
            setApproving(true);
        }
    };

    if (approving) {
        return (
            <Sheet visible title={t('approve.title')} onClose={onClose}>
                <ApprovalStep
                    reason={t('tickets.deleteApproval', {
                        ticket: title,
                        total:
                            ticket.total === null ? '' : format(ticket.total),
                    })}
                    approvers={approvers.filter((a) =>
                        mayApproveVoid(a.rights),
                    )}
                    onApproved={(id) => void remove(id)}
                    onCancel={() => setApproving(false)}
                />
            </Sheet>
        );
    }

    return (
        <Sheet
            visible
            title={t('tickets.delete', { ticket: title })}
            onClose={onClose}
            footer={
                <Button
                    label={t('tickets.deleteConfirm')}
                    onPress={confirm}
                    style={styles.flex}
                />
            }
        >
            <Text>{t('tickets.deleteExplain')}</Text>
            <Field
                label={t('tickets.deleteReason')}
                value={reason}
                onChangeText={(text) => {
                    setReason(text);
                    setError(null);
                }}
                maxLength={255}
            />
            <ErrorText message={error} />
        </Sheet>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
});
