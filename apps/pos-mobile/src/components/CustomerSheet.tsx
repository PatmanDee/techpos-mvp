import { format } from '@pos/core';
import { useEffect, useMemo, useState } from 'react';
import { FlatList, Pressable, StyleSheet, Switch, View } from 'react-native';
import { useApp } from '../app-state';
import { useCart } from '../cart/CartProvider';
import {
    customerIds,
    customerLevel,
    localSpend,
    quickAdd,
    rootOf,
    searchCustomers,
    type CustomerRow,
} from '../customers/customers';
import { saveCustomer } from '../customers/save';
import { useCustomers } from '../customers/useCustomers';
import { useRows } from '../db/hooks';
import { t, type MessageKey } from '../i18n';
import { radius, spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import { Button, ErrorText, Field, Text } from '../ui';
import { mayTakeAccountPayment } from '../credit/payment';
import { useAccount } from '../credit/useAccount';
import { accountLine } from '../receipt/receipt';
import { useWallet } from '../wallet/useWallet';
import { walletText } from '../wallet/wallet';
import { when } from '../when';
import { AccountPaymentCard } from './AccountPaymentCard';
import { Sheet } from './Sheet';

type Step = 'summary' | 'search' | 'add' | 'pay';

type SaleRow = {
    id: string;
    receipt_number: string;
    currency: string;
    rate: string;
    total_minor: number;
    device_created_at: string;
};
type RefundRow = {
    sale_id: string;
    currency: string;
    rate: string;
    total_minor: number;
};

const NO_ID = '-';

/**
 * CUS-01 to CUS-04 (ADR 0031, ADR 0025 slice 14): find a customer by name
 * or mobile number and attach them, or add one with the consent read out.
 * With a customer attached it shows what they spent and their last five
 * purchases on this till, with Change and Remove.
 */
export function CustomerSheet({
    visible,
    onClose,
    onAttach,
    onRemove,
}: {
    visible: boolean;
    onClose: () => void;
    /** The customer and the level key they buy at (customerLevel). */
    onAttach: (customerId: string, level: string) => void;
    onRemove: () => void;
}) {
    const { c } = useTheme();
    const { db, session, cashier } = useApp();
    const cart = useCart();
    const { levels, terms, rights } = useTill();
    const customers = useCustomers();
    const [step, setStep] = useState<Step>('search');
    const [query, setQuery] = useState('');
    const [form, setForm] = useState({
        name: '',
        phone: '',
        tin: '',
        vatNumber: '',
        details: false,
        messages: false,
    });
    const [error, setError] = useState<string | null>(null);
    const [existing, setExisting] = useState<CustomerRow | null>(null);
    const [saving, setSaving] = useState(false);
    const [taken, setTaken] = useState<string | null>(null);

    const attached =
        cart.customerId === null
            ? undefined
            : customers.byId.get(cart.customerId);

    useEffect(() => {
        if (visible) {
            setStep(cart.customerId === null ? 'search' : 'summary');
            setQuery('');
            setForm({
                name: '',
                phone: '',
                tin: '',
                vatNumber: '',
                details: false,
                messages: false,
            });
            setError(null);
            setExisting(null);
            setSaving(false);
            setTaken(null);
        }
        // Only when the sheet opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [visible]);

    // WAL-01: their store credit as this till knows it.
    const wallet = useWallet(
        attached === undefined ? null : attached.id,
        attached === undefined ? null : rootOf(attached, customers.rows).id,
    );
    const walletLine = walletText(wallet.balances);
    // CRD-01, CRD-02 (ADR 0033): what they owe on account, behind TillCredit.
    const credit = useAccount(
        attached === undefined ? null : attached.id,
        attached === undefined ? null : rootOf(attached, customers.rows).id,
    );
    const account = credit.on ? credit.account : null;

    const ids = useMemo(
        () =>
            attached === undefined
                ? [NO_ID]
                : customerIds(attached, customers.rows),
        [attached, customers.rows],
    );
    const marks = ids.map(() => '?').join(', ');
    const sales = useRows<SaleRow>(
        db,
        `SELECT id, receipt_number, currency, rate, total_minor, device_created_at
         FROM sales WHERE customer_id IN (${marks}) ORDER BY device_created_at DESC`,
        ids,
    );
    const refunds = useRows<RefundRow>(
        db,
        `SELECT sale_id, currency, rate, total_minor FROM refunds
         WHERE sale_id IN (SELECT id FROM sales WHERE customer_id IN (${marks}))`,
        ids,
    );
    const voids = useRows<{ sale_id: string }>(
        db,
        `SELECT sale_id FROM sale_voids
         WHERE sale_id IN (SELECT id FROM sales WHERE customer_id IN (${marks}))`,
        ids,
    );
    const spend = useMemo(() => {
        try {
            return localSpend(
                sales,
                refunds,
                new Set(voids.map((v) => v.sale_id)),
                terms.rates.base,
            );
        } catch {
            return null;
        }
    }, [sales, refunds, voids, terms.rates.base]);

    const found = useMemo(
        () => searchCustomers(customers.rows, query),
        [customers.rows, query],
    );

    const levelName = (row: CustomerRow): string => {
        const key = customerLevel(
            row,
            customers.rows,
            customers.groups,
            levels,
        );

        return levels.find((l) => l.key === key)?.name ?? key;
    };

    const attach = (row: CustomerRow): void => {
        onAttach(
            row.id,
            customerLevel(row, customers.rows, customers.groups, levels),
        );
        onClose();
    };

    const add = async (): Promise<void> => {
        if (session === null || cashier === null || saving) {
            return;
        }

        const result = quickAdd(form, customers.rows);

        if ('errors' in result) {
            const [field, key] = Object.entries(result.errors)[0] ?? [];
            const other = result.existing ?? null;

            setExisting(
                other !== null && other.archived_at === null ? other : null,
            );
            setError(
                field === undefined || key === undefined
                    ? null
                    : other === null
                      ? t(key as MessageKey)
                      : t(
                            other.archived_at === null
                                ? 'customers.errors.phone_taken'
                                : 'customers.errors.phone_archived',
                            { name: other.name },
                        ),
            );

            return;
        }

        setSaving(true);

        try {
            const id = await saveCustomer(
                db,
                session,
                cashier.membershipId,
                result.customer,
                result.messages,
            );

            // A new customer has no group or level yet: Retail.
            onAttach(id, 'retail');
            onClose();
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
            setSaving(false);
        }
    };

    const set = (field: keyof typeof form) => (value: string | boolean) =>
        setForm((current) => ({ ...current, [field]: value }));

    const footer =
        step === 'add' ? (
            <View style={styles.buttons}>
                <Button
                    kind="outline"
                    label={t('common.back')}
                    onPress={() => setStep('search')}
                    style={styles.flex}
                />
                <Button
                    label={t('customers.save')}
                    onPress={() => void add()}
                    disabled={saving}
                    style={styles.flex}
                />
            </View>
        ) : step === 'pay' ? (
            <Button
                kind="outline"
                label={t('common.back')}
                onPress={() => setStep('summary')}
            />
        ) : step === 'summary' ? (
            <View style={styles.buttons}>
                <Button
                    kind="outline"
                    label={t('customers.remove')}
                    onPress={() => {
                        onRemove();
                        onClose();
                    }}
                    style={styles.flex}
                />
                <Button
                    label={t('customers.change')}
                    onPress={() => setStep('search')}
                    style={styles.flex}
                />
            </View>
        ) : (
            <Button
                kind="outline"
                label={t('customers.new')}
                onPress={() => {
                    setForm((current) => ({
                        ...current,
                        phone: /\d{3}/.test(query) ? query : current.phone,
                        name: /\d/.test(query) ? current.name : query,
                    }));
                    setError(null);
                    setExisting(null);
                    setStep('add');
                }}
                style={styles.flex}
            />
        );

    return (
        <Sheet
            visible={visible}
            title={step === 'add' ? t('customers.new') : t('customers.title')}
            onClose={onClose}
            footer={footer}
        >
            {step === 'summary' && attached !== undefined && (
                <View style={styles.summary}>
                    <Text variant="heading">
                        {t('customers.chip', {
                            name: attached.name,
                            level: levelName(attached),
                        })}
                    </Text>
                    {attached.phone !== null && (
                        <Text variant="muted">{attached.phone}</Text>
                    )}
                    {spend !== null && (
                        <Text>
                            {t('customers.spent', {
                                amount: format(spend.inBase),
                            })}
                        </Text>
                    )}
                    {wallet.on && (
                        <Text>
                            {walletLine === null
                                ? t('customers.walletNone')
                                : t('customers.wallet', {
                                      amount: walletLine,
                                      when:
                                          wallet.asOf === null
                                              ? t('wallet.notSynced')
                                              : when(wallet.asOf),
                                  })}
                        </Text>
                    )}
                    {account !== null && (
                        <Text>
                            {t('customers.account', {
                                line: accountLine(account.balance) ?? '',
                                limit: format(account.limit),
                                when:
                                    credit.asOf === null
                                        ? t('wallet.notSynced')
                                        : when(credit.asOf),
                            })}
                        </Text>
                    )}
                    {account !== null && !account.on && (
                        <Text variant="muted">{t('customers.accountOff')}</Text>
                    )}
                    {taken !== null && <Text>{taken}</Text>}
                    {account !== null && mayTakeAccountPayment(rights) && (
                        <Button
                            kind="outline"
                            label={t('customers.takePayment')}
                            onPress={() => {
                                setTaken(null);
                                setStep('pay');
                            }}
                        />
                    )}
                    <Text variant="muted">
                        {t('customers.sales', { count: sales.length })}
                    </Text>
                    <Text variant="label">{t('customers.recent')}</Text>
                    {sales.length === 0 ? (
                        <Text variant="muted">{t('customers.noSales')}</Text>
                    ) : (
                        sales.slice(0, 5).map((sale) => (
                            <View key={sale.id} style={styles.row}>
                                <Text style={styles.flex}>
                                    {sale.receipt_number}
                                </Text>
                                <Text variant="muted">
                                    {when(sale.device_created_at)}
                                </Text>
                            </View>
                        ))
                    )}
                </View>
            )}

            {step === 'pay' && attached !== undefined && account !== null && (
                <AccountPaymentCard
                    customerId={attached.id}
                    accountCurrency={account.currency}
                    onDone={(paid) => {
                        setTaken(
                            t('customers.paymentTaken', {
                                amount: format(paid),
                            }),
                        );
                        setStep('summary');
                    }}
                />
            )}

            {step === 'search' && (
                <>
                    <Field
                        label={t('customers.search')}
                        value={query}
                        onChangeText={setQuery}
                        autoFocus
                        autoCorrect={false}
                        returnKeyType="search"
                    />
                    {query.trim() === '' ? (
                        <Text variant="muted">{t('customers.searchHint')}</Text>
                    ) : found.length === 0 ? (
                        <Text variant="muted">{t('customers.none')}</Text>
                    ) : (
                        <FlatList
                            data={found}
                            keyExtractor={(row) => row.id}
                            scrollEnabled={false}
                            renderItem={({ item }) => (
                                <Pressable
                                    accessibilityRole="button"
                                    onPress={() => attach(item)}
                                    style={({ pressed }) => [
                                        styles.result,
                                        {
                                            borderColor: c.border,
                                            backgroundColor: pressed
                                                ? c.muted
                                                : c.card,
                                        },
                                    ]}
                                >
                                    <Text variant="label">{item.name}</Text>
                                    <Text variant="muted">
                                        {[item.phone ?? '', levelName(item)]
                                            .filter((v) => v !== '')
                                            .join(' · ')}
                                    </Text>
                                </Pressable>
                            )}
                        />
                    )}
                </>
            )}

            {step === 'add' && (
                <>
                    <Field
                        label={t('customers.name')}
                        value={form.name}
                        onChangeText={set('name')}
                        maxLength={120}
                        autoFocus
                    />
                    <Field
                        label={t('customers.phone')}
                        value={form.phone}
                        onChangeText={set('phone')}
                        keyboardType="phone-pad"
                        maxLength={24}
                    />
                    <Field
                        label={t('customers.tin')}
                        value={form.tin}
                        onChangeText={set('tin')}
                        keyboardType="number-pad"
                        maxLength={16}
                    />
                    <Field
                        label={t('customers.vatNumber')}
                        value={form.vatNumber}
                        onChangeText={set('vatNumber')}
                        keyboardType="number-pad"
                        maxLength={16}
                    />
                    <Consent
                        label={t('customers.details')}
                        words={t('customers.detailsWords')}
                        value={form.details}
                        onChange={set('details')}
                    />
                    <Consent
                        label={t('customers.messages')}
                        words={t('customers.messagesWords')}
                        value={form.messages}
                        onChange={set('messages')}
                    />
                    <ErrorText message={error} />
                    {existing !== null && (
                        <Button
                            kind="outline"
                            label={t('customers.use', { name: existing.name })}
                            onPress={() => attach(existing)}
                        />
                    )}
                </>
            )}
        </Sheet>
    );
}

/** CUS-02: one consent, with the words the cashier reads out. */
function Consent({
    label,
    words,
    value,
    onChange,
}: {
    label: string;
    words: string;
    value: boolean;
    onChange: (value: boolean) => void;
}) {
    const { c } = useTheme();

    return (
        <View style={[styles.consent, { borderColor: c.border }]}>
            <View style={styles.row}>
                <Text variant="label" style={styles.flex}>
                    {label}
                </Text>
                <Switch
                    accessibilityLabel={label}
                    value={value}
                    onValueChange={onChange}
                    trackColor={{ true: c.primary, false: c.input }}
                />
            </View>
            <Text variant="muted">{words}</Text>
        </View>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    buttons: { flex: 1, flexDirection: 'row', gap: spacing.sm },
    summary: { gap: spacing.xs },
    row: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
    result: {
        borderWidth: 1,
        borderRadius: radius.md,
        padding: spacing.md,
        marginBottom: spacing.sm,
        minHeight: 48,
    },
    consent: {
        borderWidth: 1,
        borderRadius: radius.md,
        padding: spacing.md,
        gap: spacing.xs,
    },
});
