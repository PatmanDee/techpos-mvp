import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useApp } from '../app-state';
import { t } from '../i18n';
import { asQuantity } from '../quantity';
import {
    adjustmentProblem,
    reasonsFor,
    type Direction,
    type Reason,
} from '../stock/adjust';
import { quantityText, signedThousandths } from '../stock/levels';
import { saveAdjustment } from '../stock/save';
import type { StockItem } from '../stock/StockProvider';
import { spacing } from '../theme';
import { mayApproveAdjustment, needsAdjustApproval } from '../till/rights';
import { useTill } from '../till/TillProvider';
import { Button, Chip, ErrorText, Field, Row, Text } from '../ui';
import { ApprovalStep } from './ApprovalStep';
import { Sheet } from './Sheet';

/**
 * INV-03, EMP-05, ADR 0027 part 8: add or remove one item's stock on the
 * till, with a reason, offline. "Set the count to" stays in the back
 * office. People without stock.adjust need a PIN from someone who adjusts
 * stock and gives approvals. The adjustment uploads through sync; the
 * server moves the stock and flags anything that does not match.
 */
export function StockAdjustSheet({
    item,
    direction,
    level,
    hidden = false,
    onClose,
}: {
    item: StockItem;
    direction: Direction;
    level: bigint | undefined;
    /** CNT-04: the level is hidden during a blind count (ADR 0029 part 4b). */
    hidden?: boolean;
    onClose: () => void;
}) {
    const { db, session, cashier } = useApp();
    const { rights, approvers } = useTill();
    const [reason, setReason] = useState<Reason | null>(null);
    const [quantity, setQuantity] = useState('');
    const [note, setNote] = useState('');
    const [approving, setApproving] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const problem = adjustmentProblem({
        direction,
        reason,
        quantity,
        unit: item.unit,
        note,
    });
    const typed = asQuantity(quantity);
    const now = level ?? 0n;
    const after =
        typed === null
            ? null
            : now + (direction === 'add' ? 1n : -1n) * signedThousandths(typed);

    const save = async (approvedBy: string | null): Promise<void> => {
        if (
            session === null ||
            cashier === null ||
            reason === null ||
            typed === null
        ) {
            return;
        }

        setSaving(true);

        try {
            await saveAdjustment(db, session, cashier.membershipId, {
                variantId: item.id,
                direction,
                reason,
                quantity: typed,
                note: note.trim() === '' ? null : note.trim().slice(0, 500),
                approvedBy,
            });
            onClose();
        } catch (e) {
            setSaving(false);
            setApproving(false);
            setError(e instanceof Error ? e.message : String(e));
        }
    };

    const submit = (): void => {
        if (problem !== null) {
            setError(t(problem));

            return;
        }

        if (needsAdjustApproval(rights)) {
            setApproving(true);

            return;
        }

        void save(null);
    };

    const title = t(
        direction === 'add'
            ? 'stock.adjust.titleAdd'
            : 'stock.adjust.titleRemove',
        { name: item.name },
    );

    if (approving) {
        return (
            <Sheet visible title={t('approve.title')} onClose={onClose}>
                <ApprovalStep
                    reason={t('stock.adjust.approval')}
                    approvers={approvers.filter((a) =>
                        mayApproveAdjustment(a.rights),
                    )}
                    onApproved={(id) => void save(id)}
                    onCancel={() => setApproving(false)}
                />
            </Sheet>
        );
    }

    return (
        <Sheet
            visible
            title={title}
            onClose={onClose}
            footer={
                <Button
                    label={t('stock.adjust.save')}
                    onPress={submit}
                    disabled={saving}
                    style={styles.flex}
                />
            }
        >
            <Text variant="label">{t('stock.adjust.why')}</Text>
            <View style={styles.chips}>
                {reasonsFor(direction).map((r) => (
                    <Chip
                        key={r}
                        label={t(`stock.reason.${r}`)}
                        selected={reason === r}
                        onPress={() => {
                            setReason(r);
                            setError(null);
                        }}
                    />
                ))}
            </View>
            <Field
                label={t('stock.adjust.howMany', { unit: item.unit })}
                value={quantity}
                onChangeText={(text) => {
                    setQuantity(text.replace(',', '.'));
                    setError(null);
                }}
                keyboardType={
                    item.unit === 'each' ? 'number-pad' : 'decimal-pad'
                }
                maxLength={10}
            />
            {after !== null && !hidden && (
                <Row>
                    <Text variant="muted">
                        {t('stock.adjust.after', {
                            now: quantityText(now),
                            after: quantityText(after),
                        })}
                    </Text>
                </Row>
            )}
            <Field
                label={t(
                    reason === 'other'
                        ? 'stock.adjust.note'
                        : 'stock.adjust.noteOptional',
                )}
                value={note}
                onChangeText={setNote}
                maxLength={500}
            />
            <ErrorText message={error} />
        </Sheet>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    chips: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: spacing.sm,
        paddingBottom: spacing.sm,
    },
});
