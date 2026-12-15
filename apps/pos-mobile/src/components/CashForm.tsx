import { format, type ExchangeRates } from '@pos/core';
import { useState } from 'react';
import { parseAmount } from '../amount';
import { t, type MessageKey } from '../i18n';
import {
    cashEntry,
    cashReasons,
    EXPENSE_CATEGORIES,
    type CashCurrency,
    type CashEntry,
    type CashReason,
    type ExpenseCategory,
} from '../shifts/shift';
import type { CashEventKind } from '../shifts/sql';
import type { useTill } from '../till/TillProvider';
import { Button, Card, Chip, ErrorText, Field, Row, Text } from '../ui';
import { ApprovalStep } from './ApprovalStep';

export const CASH_LABELS: Record<CashEventKind, MessageKey> = {
    pay_in: 'shift.cash.payIn',
    pay_out: 'shift.cash.payOut',
    drop: 'shift.cash.drop',
    no_sale: 'shift.cash.noSale',
};

/**
 * SHF-02 to SHF-04, SHF-10: cash in or out of the drawer, or opening it.
 * While TillExpenses is on, a pay-out can be an expense with its category
 * (EXP-01, ADR 0035). Without the right, a manager's PIN saves it.
 */
export function CashForm({
    event,
    currencies,
    rates,
    expenses,
    allowed,
    approvers,
    onSave,
}: {
    event: CashEventKind;
    currencies: CashCurrency[];
    rates: ExchangeRates;
    expenses: boolean;
    allowed: boolean;
    approvers: ReturnType<typeof useTill>['approvers'];
    onSave: (entry: CashEntry, approvedBy: string | null) => Promise<void>;
}) {
    const [currency, setCurrency] = useState(currencies[0]?.code ?? 'USD');
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState<CashReason>(
        event === 'pay_in' ? 'float_top_up' : 'petty_cash',
    );
    const [category, setCategory] = useState<ExpenseCategory | null>(null);
    const [note, setNote] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [approving, setApproving] = useState<CashEntry | null>(null);
    const moves = event !== 'no_sale';
    const reasons = cashReasons(event, expenses);
    const parsed = moves ? parseAmount(amount, currency) : null;

    const submit = (): void => {
        const entry = cashEntry(
            event,
            { amount: parsed, reason, category, note },
            rates,
        );

        if (typeof entry === 'string') {
            setError(t(entry));

            return;
        }

        setError(null);

        if (allowed) {
            void onSave(entry, null);
        } else {
            setApproving(entry);
        }
    };

    if (approving !== null) {
        return (
            <ApprovalStep
                reason={t(`shift.cash.approval.${event}`, {
                    amount: parsed === null ? '' : format(parsed),
                })}
                approvers={approvers}
                onApproved={(id) => void onSave(approving, id)}
                onCancel={() => setApproving(null)}
            />
        );
    }

    return (
        <Card>
            <Text variant="heading">{t(CASH_LABELS[event])}</Text>
            {moves && (
                <>
                    <Text variant="label">{t('shift.cash.currency')}</Text>
                    <Row>
                        {currencies.map((cur) => (
                            <Chip
                                key={cur.code}
                                label={cur.code}
                                selected={currency === cur.code}
                                onPress={() => setCurrency(cur.code)}
                            />
                        ))}
                    </Row>
                    <Field
                        label={t('shift.cash.amount')}
                        inputMode="decimal"
                        keyboardType="decimal-pad"
                        value={amount}
                        onChangeText={setAmount}
                    />
                </>
            )}
            {reasons.length > 0 && (
                <>
                    <Text variant="label">{t('shift.cash.reason')}</Text>
                    <Row>
                        {reasons.map((r) => (
                            <Chip
                                key={r}
                                label={t(`shift.reason.${r}`)}
                                selected={reason === r}
                                onPress={() => setReason(r)}
                            />
                        ))}
                    </Row>
                    {reason === 'expense' && (
                        <>
                            <Text variant="label">
                                {t('shift.cash.category')}
                            </Text>
                            <Row>
                                {EXPENSE_CATEGORIES.map((c) => (
                                    <Chip
                                        key={c}
                                        label={t(`shift.category.${c}`)}
                                        selected={category === c}
                                        onPress={() => setCategory(c)}
                                    />
                                ))}
                            </Row>
                        </>
                    )}
                    {reason === 'stock_purchase' && (
                        <Text variant="muted">
                            {t('shift.cash.stock.hint')}
                        </Text>
                    )}
                    <Field
                        label={t('shift.cash.note')}
                        value={note}
                        maxLength={255}
                        onChangeText={setNote}
                    />
                </>
            )}
            <ErrorText message={error} />
            <Button label={t('shift.cash.save')} onPress={submit} />
        </Card>
    );
}
