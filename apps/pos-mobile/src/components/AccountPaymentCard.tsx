import { format, money, type Money } from '@pos/core';
import { useState } from 'react';
import { parseAmount } from '../amount';
import { useApp } from '../app-state';
import { paymentAmounts } from '../credit/payment';
import { saveAccountPayment } from '../credit/save';
import { useRows } from '../db/hooks';
import { t } from '../i18n';
import {
    cleanReference,
    methodName,
    referenceLabel,
    tillMethods,
    type PaymentMethodRow,
} from '../till/payments';
import { useTill } from '../till/TillProvider';
import { Button, Card, Chip, ErrorText, Field, Row, Text } from '../ui';

/**
 * CRD-03, ADR 0034 slice 4c: a customer pays off their account at the
 * till, in cash or by any electronic method, in any accepted currency.
 * It is converted once into the account's currency at today's rate and
 * taken off the balance here until the server's copy comes back. Cash
 * goes into the open shift's drawer.
 */
export function AccountPaymentCard({
    customerId,
    accountCurrency,
    onDone,
}: {
    customerId: string;
    accountCurrency: string;
    onDone: (paid: Money) => void;
}) {
    const { db, session, cashier } = useApp();
    const { terms, currencies } = useTill();
    const methodRows = useRows<PaymentMethodRow>(
        db,
        'SELECT id, key, name, enabled, currencies, needs_reference, position FROM payment_methods',
    );
    const methods = tillMethods(methodRows, currencies).filter(
        (m) => m.kind === 'cash' || m.kind === 'electronic',
    );
    const [methodId, setMethodId] = useState<string | null>(null);
    const [currency, setCurrency] = useState(accountCurrency);
    const [amountText, setAmountText] = useState('');
    const [reference, setReference] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const method = methods.find((m) => m.id === methodId) ?? methods[0];
    const payCurrencies = (method?.currencies ?? []).filter((code) =>
        terms.rates.supports(code),
    );
    const chosen = payCurrencies.includes(currency)
        ? currency
        : (payCurrencies[0] ?? accountCurrency);
    const paid = parseAmount(amountText, chosen);
    const amounts =
        paid === null
            ? null
            : paymentAmounts(terms.rates, paid, accountCurrency);

    const save = async (): Promise<void> => {
        if (method === undefined || session === null || cashier === null) {
            return;
        }

        if (paid === null || amounts === null) {
            setError(t('credit.pay.invalid'));

            return;
        }

        const ref = cleanReference(reference);

        if (method.needsReference && ref === null) {
            setError(t('credit.pay.referenceNeeded'));

            return;
        }

        setSaving(true);

        try {
            await saveAccountPayment(db, session, {
                customerId,
                membershipId: cashier.membershipId,
                paymentMethodId: method.id,
                method:
                    method.kind === 'cash' ? 'cash' : (method.key ?? 'custom'),
                currency: paid.currency,
                amountMinor: paid.minor,
                rate: amounts.rate,
                accountCurrency,
                accountMinor: amounts.accountMinor,
                accountRate: amounts.accountRate,
                reference: ref,
            });
            onDone(paid);
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
            setSaving(false);
        }
    };

    return (
        <Card>
            <Text variant="heading">{t('credit.pay.title')}</Text>
            <Text variant="label">{t('pay.method')}</Text>
            <Row>
                {methods.map((m) => (
                    <Chip
                        key={m.id}
                        label={methodName(m.key, m.name)}
                        selected={method?.id === m.id}
                        onPress={() => setMethodId(m.id)}
                    />
                ))}
            </Row>
            <Text variant="label">{t('shift.cash.currency')}</Text>
            <Row>
                {payCurrencies.map((code) => (
                    <Chip
                        key={code}
                        label={code}
                        selected={chosen === code}
                        onPress={() => setCurrency(code)}
                    />
                ))}
            </Row>
            <Field
                label={t('shift.cash.amount')}
                inputMode="decimal"
                keyboardType="decimal-pad"
                value={amountText}
                onChangeText={setAmountText}
            />
            {amounts !== null && chosen !== accountCurrency && (
                <Text variant="muted">
                    {t('credit.pay.converted', {
                        amount: format(
                            money(accountCurrency, amounts.accountMinor),
                        ),
                    })}
                </Text>
            )}
            {method?.needsReference === true && (
                <Field
                    label={referenceLabel(method.key)}
                    value={reference}
                    onChangeText={setReference}
                    autoCorrect={false}
                />
            )}
            <ErrorText message={error} />
            <Button
                label={
                    paid === null
                        ? t('credit.pay.save')
                        : t('credit.pay.saveAmount', { amount: format(paid) })
                }
                onPress={() => void save()}
                disabled={saving || method === undefined}
            />
        </Card>
    );
}
