import {
    format,
    money,
    type CompletedSettlement,
    type ExchangeRates,
    type Money,
} from '@pos/core';
import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useMemo, useState } from 'react';
import { ScrollView, Text } from 'react-native';
import { BASE_CURRENCY, CASH_DENOMINATIONS } from '../config';
import { recordMetric } from '../db/database';
import { t } from '../i18n';
import {
    cartFor,
    newSettlement,
    parseAmount,
    saveSale,
    shopRates,
} from '../sale';
import type { Session } from '../session';
import {
    Body,
    Button,
    Choice,
    ErrorText,
    Field,
    Row,
    styles,
    Title,
} from '../ui';
import type { Cashier } from './UnlockScreen';

/**
 * Spike sale (Stage 2.5): one item priced in USD, paid in cash in any mix
 * of enabled currencies, change in one currency. All maths is @pos/core.
 */
const CURRENCIES = Object.keys(CASH_DENOMINATIONS);

export function SellScreen({
    db,
    session,
    cashier,
}: {
    db: PowerSyncDatabase;
    session: Session;
    cashier: Cashier;
}) {
    const [rates, setRates] = useState<ExchangeRates | null>(null);
    const [name, setName] = useState('Bread');
    const [price, setPrice] = useState('9.50');
    const [quantity, setQuantity] = useState('1');
    const [tenders, setTenders] = useState<Money[]>([]);
    const [tenderText, setTenderText] = useState('');
    const [tenderCurrency, setTenderCurrency] = useState(BASE_CURRENCY);
    const [changeCurrency, setChangeCurrency] = useState(BASE_CURRENCY);
    const [message, setMessage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        void shopRates(db).then(setRates);
    }, [db]);

    const unitPrice = parseAmount(price, BASE_CURRENCY);
    const cart = useMemo(() => {
        try {
            return unitPrice === null
                ? null
                : cartFor({ name, unitPrice, quantity });
        } catch {
            return null;
        }
    }, [name, price, quantity]);

    /** Replays the tenders into a settlement: what is left, and the change. */
    const state = useMemo(() => {
        if (cart === null || rates === null) {
            return null;
        }

        try {
            const settlement = newSettlement(cart.total, rates);

            for (const tender of tenders) {
                settlement.pay('cash', 'cash', tender);
            }

            const remaining = settlement.remaining();
            const changeDue = settlement.changeDue();
            let completed: CompletedSettlement | null = null;
            let change: Money | null = null;

            if (remaining.minor === 0) {
                if (changeDue.minor > 0) {
                    change = settlement.suggestChange(changeCurrency);
                    settlement.giveChange('cash', change);
                }

                completed = settlement.complete();
            }

            return {
                remaining,
                changeDue,
                change,
                completed,
                problem: null as string | null,
            };
        } catch (e) {
            return {
                remaining: null,
                changeDue: null,
                change: null,
                completed: null,
                problem: e instanceof Error ? e.message : String(e),
            };
        }
    }, [cart, rates, tenders, changeCurrency]);

    const addTender = (): void => {
        const amount = parseAmount(tenderText, tenderCurrency);

        if (amount === null || amount.minor <= 0) {
            return;
        }

        setTenders([...tenders, amount]);
        setTenderText('');
    };

    const complete = async (): Promise<void> => {
        if (state?.completed == null || rates === null || unitPrice === null) {
            return;
        }

        setSaving(true);
        setError(null);

        try {
            const { receiptNumber, ms } = await saveSale(
                db,
                session,
                cashier.membershipId,
                { name, unitPrice, quantity },
                state.completed,
                rates,
            );
            await recordMetric(db, 'sale_write_ms', ms, {
                receiptNumber,
                tenders: tenders.length,
            });
            setMessage(t('sell.saved', { receipt: receiptNumber, ms }));
            setTenders([]);
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        } finally {
            setSaving(false);
        }
    };

    return (
        <ScrollView
            contentContainerStyle={styles.screen}
            keyboardShouldPersistTaps="handled"
        >
            <Title>{t('sell.title')}</Title>
            <Field label={t('sell.item')} value={name} onChangeText={setName} />
            <Row>
                <Field
                    label={t('sell.price')}
                    value={price}
                    onChangeText={setPrice}
                    keyboardType="decimal-pad"
                />
                <Field
                    label={t('sell.quantity')}
                    value={quantity}
                    onChangeText={setQuantity}
                    keyboardType="decimal-pad"
                />
            </Row>

            {cart !== null && (
                <>
                    <Body>{t('sell.total')}</Body>
                    <Text style={styles.amount}>{format(cart.total)}</Text>
                    <Text style={styles.small}>
                        {t('sell.vat', { amount: format(cart.taxTotal) })}
                    </Text>
                </>
            )}

            <Title>{t('sell.pay')}</Title>
            <Row>
                {CURRENCIES.map((c) => (
                    <Choice
                        key={c}
                        label={c}
                        selected={c === tenderCurrency}
                        onPress={() => setTenderCurrency(c)}
                    />
                ))}
            </Row>
            <Field
                label={`${t('sell.tender')} (${tenderCurrency})`}
                value={tenderText}
                onChangeText={setTenderText}
                keyboardType="decimal-pad"
            />
            <Button
                label={t('sell.addTender')}
                onPress={addTender}
                secondary
                disabled={state?.remaining?.minor === 0}
            />

            {tenders.map((tender, i) => (
                <Text key={i} style={styles.body}>
                    {format(tender)}
                    {rates !== null && tender.currency !== BASE_CURRENCY
                        ? `  = ${format(rates.convert(tender, BASE_CURRENCY))}`
                        : ''}
                </Text>
            ))}

            {state?.remaining != null && state.remaining.minor > 0 && (
                <Body>{`${t('sell.remaining')}: ${format(state.remaining)}`}</Body>
            )}

            {state?.changeDue != null && state.changeDue.minor > 0 && (
                <>
                    <Body>{`${t('sell.changeDue')}: ${format(state.changeDue)}`}</Body>
                    <Body>{t('sell.changeIn')}</Body>
                    <Row>
                        {CURRENCIES.map((c) => (
                            <Choice
                                key={c}
                                label={c}
                                selected={c === changeCurrency}
                                onPress={() => setChangeCurrency(c)}
                            />
                        ))}
                    </Row>
                    {state.change !== null && (
                        <Text style={styles.amount}>
                            {format(state.change)}
                        </Text>
                    )}
                </>
            )}

            <ErrorText message={state?.problem ?? error} />
            <Button
                label={t('sell.complete')}
                onPress={() => void complete()}
                disabled={saving || state?.completed == null}
            />
            {message !== null && <Body>{message}</Body>}
            <Text style={styles.small}>
                {format(money(BASE_CURRENCY, 100))} = {rates?.rateText('ZWG')}{' '}
                ZWG = {rates?.rateText('ZAR')} ZAR
            </Text>
        </ScrollView>
    );
}
