import {
    compare,
    format,
    fractionDigits,
    minus,
    money,
    negated,
    paymentFees,
    plus,
    quickCash,
    zero,
    type Money,
} from '@pos/core';
import { Redirect, router } from 'expo-router';
import { ArrowLeft, X } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import {
    ScrollView,
    StyleSheet,
    useWindowDimensions,
    View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { parseAmount, typeKey } from '../amount';
import { useApp } from '../app-state';
import { useCart } from '../cart/CartProvider';
import { AmountDisplay } from '../components/AmountDisplay';
import { AmountPad } from '../components/AmountPad';
import { MethodIcon } from '../components/MethodIcon';
import { MethodTiles } from '../components/MethodTiles';
import {
    PayBackCard,
    referencesMissing,
    type Given,
} from '../components/PayBackCard';
import { recordMetric } from '../db/database';
import { useRows } from '../db/hooks';
import { exchangeSteps, planExchange, withCredit } from '../exchange/exchange';
import { useExchange } from '../exchange/ExchangeProvider';
import { saveExchange } from '../exchange/save';
import { t } from '../i18n';
import { pressKey } from '../keypad';
import { payPaneWidth, widthClass } from '../layout';
import {
    exactFor,
    previewAdjustment,
    settle,
    type PayState,
    type PayTender,
} from '../pay/settle';
import { methodDiscountSaleLines, saleLinesOf } from '../cart/totals';
import { payBack, refundRates } from '../refund/refund';
import { prepareSale, saveSale, type SaleLine } from '../sale';
import { spacing, useTheme } from '../theme';
import {
    cleanReference,
    feeRulesFor,
    methodName,
    methodPriceFor,
    methodPriceText,
    missingReferences,
    REFERENCE_LENGTH,
    referenceLabel,
    referenceRequired,
    tillMethods,
    type FeeRuleRow,
    type ImttRateRow,
    type MethodPriceRow,
    type PaymentMethodRow,
    type TillMethod,
} from '../till/payments';
import { mayApproveCreditLimit, maySellOnAccount } from '../till/rights';
import { useTill } from '../till/TillProvider';
import { rootOf } from '../customers/customers';
import { useCustomers } from '../customers/useCustomers';
import { spendableIn } from '../wallet/wallet';
import { useWallet } from '../wallet/useWallet';
import { accountCheck } from '../credit/credit';
import { useAccount } from '../credit/useAccount';
import { ApprovalStep } from '../components/ApprovalStep';
import { Sheet } from '../components/Sheet';
import { Button, Card, Chip, ErrorText, Field, IconButton, Text } from '../ui';
import { dayKey, when } from '../when';

/**
 * Pay (POS-08, CUR-05 to CUR-09, ADR 0025 section 6). Pick the currency and
 * method, tap a quick-cash amount or key one in; each tender becomes a line
 * and "Still to pay" or "Change" follows live. Change can be split across
 * currencies. Every number comes from a Settlement replayed in @pos/core
 * (src/pay/settle.ts), and Complete sale writes the sale in one local
 * transaction, online or offline (POS-11).
 *
 * In an exchange (RET-04, ADR 0026 part 9) the returned goods' credit is the
 * first tender, fixed. When it is more than the new items, the rest is paid
 * back at the original sale's stored rates (PayBackCard), and Complete
 * writes the refund and the sale together.
 */
type Entry = { for: 'tender' | 'change'; text: string };

export default function Pay() {
    const { db, session, cashier } = useApp();
    const { c, tint } = useTheme();
    const { width } = useWindowDimensions();
    const wide = widthClass(width) !== 'compact';
    const { terms, currencies, taxFor, levels, rights, approvers } = useTill();
    const cart = useCart();
    const [now] = useState(() => new Date());

    const methodRows = useRows<PaymentMethodRow>(
        db,
        'SELECT id, key, name, enabled, currencies, needs_reference, position FROM payment_methods',
    );
    const priceRows = useRows<MethodPriceRow>(
        db,
        'SELECT payment_method_id, currency, type, percent, fixed_minor, effective_at, seq FROM payment_method_prices',
    );
    const feeRows = useRows<FeeRuleRow>(
        db,
        'SELECT payment_method_id, currency, percent, fixed_minor, business_bears_imtt, effective_at, seq FROM payment_fee_rules',
    );
    const imttRows = useRows<ImttRateRow>(
        db,
        'SELECT currency, rate_percent, effective_from FROM imtt_rates',
    );

    // WAL-01, ADR 0032: the attached customer's store credit, as this till knows it.
    const customers = useCustomers();
    const customerRow =
        cart.customerId === null
            ? null
            : (customers.byId.get(cart.customerId) ?? null);
    const wallet = useWallet(
        cart.customerId,
        customerRow === null ? null : rootOf(customerRow, customers.rows).id,
    );
    const walletAllowed = wallet.on && customerRow !== null;
    const [restToWallet, setRestToWallet] = useState(false);

    // CRD-01, CRD-02, ADR 0033: the customer's account, behind TillCredit, for
    // a cashier who may sell on account; a manager approves going over the limit.
    const creditBook = useAccount(
        cart.customerId,
        customerRow === null ? null : rootOf(customerRow, customers.rows).id,
    );
    const account =
        creditBook.on &&
        creditBook.account?.on === true &&
        maySellOnAccount(rights)
            ? creditBook.account
            : null;
    const [creditApprovedBy, setCreditApprovedBy] = useState<string | null>(
        null,
    );
    const [overLimit, setOverLimit] = useState<Money | null>(null);

    const methods = useMemo(
        () =>
            tillMethods(methodRows, currencies, {
                wallet: walletAllowed,
                account: account?.currency ?? null,
            }),
        [methodRows, currencies, walletAllowed, account?.currency],
    );
    const changeCurrencies = currencies.filter(
        (code) => terms.cash[code] !== undefined,
    );

    const [currency, setCurrency] = useState(terms.currency);
    const [methodId, setMethodId] = useState<string | null>(null);
    const [tenders, setTenders] = useState<PayTender[]>([]);
    const [changeGiven, setChangeGiven] = useState<Money[]>([]);
    const [changeCurrency, setChangeCurrency] = useState(
        changeCurrencies.includes(terms.currency)
            ? terms.currency
            : (changeCurrencies[0] ?? terms.currency),
    );
    const [entry, setEntry] = useState<Entry | null>(null);
    const [saving, setSaving] = useState(false);
    // Set once the sale is saved, so the emptied cart does not send us back to Sell.
    const [finished, setFinished] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const due = cart.totals?.total ?? null;

    // RET-04: the exchange credit goes first; the cashier's tenders follow.
    const { exchange, clear: clearExchange } = useExchange();
    const [given, setGiven] = useState<Given[]>([]);
    const split =
        exchange === null || due === null
            ? null
            : planExchange(exchange.plan.total, due);
    const credit = split?.credit ?? null;
    const allTenders = useMemo(
        () => (credit === null ? tenders : withCredit(credit, tenders)),
        [credit, tenders],
    );
    const locked = allTenders.length - tenders.length;
    const backRates = useMemo(() => {
        if (exchange === null) {
            return null;
        }

        try {
            return refundRates(exchange.sale, exchange.parts, terms.rates);
        } catch {
            return null;
        }
    }, [exchange, terms.rates]);
    const payingBack = useMemo(
        () =>
            exchange === null || split === null || backRates === null
                ? null
                : payBack(
                      exchange.plan.total,
                      backRates,
                      terms.cash,
                      terms.changeRounding,
                      exchangeSteps(split.credit, given),
                  ),
        [exchange, split, backRates, terms.cash, terms.changeRounding, given],
    );

    // The chosen method, if it takes the chosen currency; otherwise the first that does.
    const takesCurrency = methods.filter((m) =>
        m.currencies.includes(currency),
    );
    const method: TillMethod | null =
        takesCurrency.find((m) => m.id === methodId) ??
        takesCurrency[0] ??
        null;
    const rule =
        method === null
            ? null
            : methodPriceFor(priceRows, method.id, terms.currency, now);
    const fees =
        method === null
            ? []
            : feeRulesFor(
                  feeRows,
                  imttRows,
                  method,
                  currency,
                  now,
                  dayKey(now),
              );

    const state: PayState | null = useMemo(
        () =>
            due === null
                ? null
                : settle(
                      due,
                      terms,
                      allTenders,
                      changeGiven,
                      changeCurrency,
                      walletAllowed && restToWallet,
                  ),
        [
            due,
            terms,
            allTenders,
            changeGiven,
            changeCurrency,
            walletAllowed,
            restToWallet,
        ],
    );

    if (session === null || cashier === null) {
        return <Redirect href="/unlock" />;
    }

    if (finished) {
        return null;
    }

    if (due === null || state === null) {
        return <Redirect href="/sell" />;
    }

    const paying = state.remaining.minor > 0;
    const exact =
        paying && method !== null
            ? exactFor(due, terms, allTenders, currency, rule)
            : null;
    // WAL-01: a wallet tender takes no more than the credit left to spend in its currency.
    const walletLeft =
        method?.kind === 'wallet'
            ? tenders
                  .filter(
                      (x) =>
                          x.method.kind === 'wallet' &&
                          x.amount.currency === currency,
                  )
                  .reduce(
                      (left, x) => minus(left, x.amount),
                      spendableIn(wallet.balances, currency),
                  )
            : null;
    const quick =
        exact === null || method === null
            ? []
            : method.kind === 'cash'
              ? quickCash(exact)
              : walletLeft !== null
                ? walletLeft.minor <= 0
                    ? []
                    : [compare(walletLeft, exact) < 0 ? walletLeft : exact]
                : [exact];
    const adjustment = previewAdjustment(state.remaining, rule);
    const fee =
        exact !== null && fees.length > 0
            ? paymentFees(exact, fees).total
            : null;
    // On wide screens the keypad is always there while money is owed.
    const active: Entry | null =
        entry ??
        (wide && paying && methods.length > 0
            ? { for: 'tender', text: '' }
            : null);
    const entryCurrency = active?.for === 'change' ? changeCurrency : currency;
    const entryAmount =
        active === null ? null : parseAmount(active.text, entryCurrency);

    // CRD-02: what this sale already puts on the account.
    const onAccount = tenders
        .filter((x) => x.method.kind === 'account')
        .reduce((total, x) => plus(total, x.amount), zero(currency));

    /** Adds a tender, unless the kernel would refuse it. */
    const addTender = (amount: Money, approved = false): void => {
        if (method === null || amount.minor <= 0) {
            return;
        }

        if (
            method.kind === 'account' &&
            account !== null &&
            !approved &&
            creditApprovedBy === null &&
            accountCheck(account, onAccount, amount) === 'over_limit'
        ) {
            setOverLimit(amount);

            return;
        }

        if (walletLeft !== null && compare(amount, walletLeft) > 0) {
            setError(
                t('pay.walletShort', {
                    amount: format(
                        walletLeft.minor < 0 ? zero(currency) : walletLeft,
                    ),
                }),
            );

            return;
        }

        const next = [...tenders, { method, amount, rule, fees }];
        const tried = settle(
            due,
            terms,
            credit === null ? next : withCredit(credit, next),
            [],
            changeCurrency,
        );

        if (tried.problem !== null) {
            setError(
                t('pay.tooMuch', {
                    method: methodName(method.key, method.name),
                    amount: exact === null ? '' : format(exact),
                }),
            );

            return;
        }

        setError(null);
        setTenders(next);
        setChangeGiven([]);
        setEntry(null);
    };

    /** PAY-10: the reference is typed on the tender line, kept as typed until the sale is saved. */
    const setReference = (index: number, reference: string): void => {
        setTenders(
            tenders.map((tender, i) =>
                i === index ? { ...tender, reference } : tender,
            ),
        );
    };

    const removeTender = (index: number): void => {
        setTenders(tenders.filter((_, i) => i !== index));
        setChangeGiven([]);
        setError(null);
    };

    const addChange = (amount: Money): void => {
        if (amount.minor <= 0) {
            return;
        }

        const next = [...changeGiven, amount];
        const tried = settle(due, terms, allTenders, next, changeCurrency);

        if (tried.problem !== null) {
            setError(
                t('pay.badChange', {
                    currency: amount.currency,
                    smallest: format(
                        money(
                            amount.currency,
                            terms.cash[amount.currency] ?? 1,
                        ),
                    ),
                }),
            );

            return;
        }

        setError(null);
        setChangeGiven(next);
        setEntry(null);
    };

    const addEntry = (): void => {
        if (entryAmount === null || active === null) {
            return;
        }

        if (active.for === 'change') {
            addChange(entryAmount);
        } else {
            addTender(entryAmount);
        }
    };

    // Each surcharge becomes its own tax-inclusive, standard-rated line
    // (ADR 0009, ADR 0019); each method discount one negative tax-inclusive
    // line per VAT category of the cart (ADR 0025).
    const standard = taxFor('standard');
    const cartTotals = cart.totals;
    const surcharged = state.lines.filter(
        (l) => l.adjustment !== null && l.adjustment.minor > 0,
    );
    const surchargeLines: SaleLine[] | null =
        surcharged.length > 0 && standard === null
            ? null
            : [
                  ...surcharged.map((l) => ({
                      itemId: null,
                      kind: 'surcharge' as const,
                      name: t('pay.surchargeLine', {
                          method: methodName(
                              l.tender.method.key,
                              l.tender.method.name,
                          ),
                      }),
                      unitPrice: l.adjustment ?? money(terms.currency, 0),
                      quantity: '1',
                      taxCategory: standard ?? { code: 'standard', rate: '0' },
                      priceIncludesTax: true,
                  })),
                  ...(cartTotals === null
                      ? []
                      : state.lines.flatMap((l) =>
                            l.adjustment !== null && l.adjustment.minor < 0
                                ? methodDiscountSaleLines(
                                      l.adjustment,
                                      cart.lines,
                                      cartTotals,
                                      t('pay.discountLine', {
                                          method: methodName(
                                              l.tender.method.key,
                                              l.tender.method.name,
                                          ),
                                      }),
                                  )
                                : [],
                        )),
              ];

    const complete = async (): Promise<void> => {
        const completed = state.completed;

        if (completed === null || surchargeLines === null || saving) {
            return;
        }

        setSaving(true);
        setError(null);

        const saleLines = [...saleLinesOf(cart.lines), ...surchargeLines];
        const methods = state.lines.map((line, i) => ({
            id: line.tender.method.id,
            key: line.tender.method.key,
            fee: line.fee,
            reference: cleanReference(allTenders[i]?.reference),
        }));
        const extras = {
            ...(cart.cartDiscount === null
                ? {}
                : {
                      cartDiscount: cart.cartDiscount.discount,
                      cartDiscountApprovedBy: cart.cartDiscount.approvedBy,
                  }),
            priceLevelId:
                cart.level === 'retail'
                    ? null
                    : (levels.find((l) => l.key === cart.level)?.id ?? null),
            priceLevelApprovedBy: cart.levelApprovedBy,
            // POS-07, ADR 0031: the customer, by id only.
            customerId: cart.customerId,
            // CRD-02, ADR 0033: the manager who approved going over the limit.
            creditApprovedBy: tenders.some((x) => x.method.kind === 'account')
                ? creditApprovedBy
                : null,
            // ADR 0030: paying the cart closes the ticket it came from.
            ticketId: cart.ticket?.id ?? null,
            // TKT-02: tickets added to it close as merged in the same transaction.
            mergedTickets: cart.merged.map((m) => ({
                id: m.id,
                basedOn: m.basedOn,
            })),
        };

        try {
            let saleId: string;

            if (exchange !== null) {
                // RET-04: the refund and the new sale, in one transaction.
                if (
                    split === null ||
                    payingBack === null ||
                    payingBack.rounding === null
                ) {
                    throw new Error(t('exchange.otherCurrency'));
                }

                const credited = split.credit.minor > 0 ? 1 : 0;
                const saved = await saveExchange(
                    db,
                    session,
                    cashier.membershipId,
                    {
                        sale: exchange.sale,
                        lines: exchange.lines,
                        plan: exchange.plan,
                        damaged: new Set(exchange.damaged),
                        payouts: payingBack.parts.map((part, i) => ({
                            part,
                            paymentMethodId:
                                i < credited
                                    ? null
                                    : (given[i - credited]?.paymentMethodId ??
                                      null),
                            reference:
                                i < credited
                                    ? null
                                    : cleanReference(
                                          given[i - credited]?.reference,
                                      ),
                        })),
                        rounding: payingBack.rounding,
                        approvedBy: exchange.approvedBy,
                        reason: exchange.reason,
                    },
                    prepareSale(saleLines, completed, terms, methods, extras),
                );
                saleId = saved.saleId;
            } else {
                const saved = await saveSale(
                    db,
                    session,
                    cashier.membershipId,
                    saleLines,
                    completed,
                    terms,
                    methods,
                    extras,
                );
                saleId = saved.saleId;
                await recordMetric(db, 'sale_write_ms', saved.ms, {
                    receiptNumber: saved.receiptNumber,
                    lines: cart.lines.length,
                    tenders: tenders.length,
                });
            }

            setFinished(true);
            router.replace({ pathname: '/done', params: { saleId } });
            cart.clear();
            clearExchange();
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
            setSaving(false);
        }
    };

    const summary = (
        <SummaryCard
            state={state}
            due={due}
            hasTenders={allTenders.length > 0}
            others={
                paying
                    ? currencies
                          .filter((code) => code !== terms.currency)
                          .map((code) =>
                              exactFor(due, terms, allTenders, code, null),
                          )
                    : []
            }
        />
    );

    const tenderList =
        state.lines.length === 0 ? null : (
            <Card>
                {state.lines.map((line, i) => {
                    const name = methodName(
                        line.tender.method.key,
                        line.tender.method.name,
                    );
                    const amount = format(line.tender.amount);
                    const converted =
                        line.tender.amount.currency === terms.currency
                            ? amount
                            : t('pay.converted', {
                                  amount,
                                  converted: format(line.inSaleCurrency),
                              });

                    return (
                        <View key={i} style={styles.line}>
                            <MethodIcon
                                methodKey={line.tender.method.key}
                                color={c.mutedForeground}
                            />
                            <View style={styles.flex}>
                                <Text variant="label">{`${name} · ${converted}`}</Text>
                                {line.adjustment !== null && (
                                    <Text variant="muted">
                                        {line.adjustment.minor > 0
                                            ? t('pay.includesSurcharge', {
                                                  amount: format(
                                                      line.adjustment,
                                                  ),
                                              })
                                            : t('pay.includesDiscount', {
                                                  amount: format(
                                                      negated(line.adjustment),
                                                  ),
                                              })}
                                    </Text>
                                )}
                                {line.fee !== null && line.fee.minor > 0 && (
                                    <Text variant="muted">
                                        {t('pay.fee', {
                                            amount: format(line.fee),
                                        })}
                                    </Text>
                                )}
                                {referenceRequired(line.tender.method) && (
                                    <Field
                                        label={referenceLabel(
                                            line.tender.method.key,
                                        )}
                                        value={
                                            tenders[i - locked]?.reference ?? ''
                                        }
                                        onChangeText={(text) =>
                                            setReference(i - locked, text)
                                        }
                                        maxLength={REFERENCE_LENGTH}
                                        autoCapitalize="characters"
                                        autoCorrect={false}
                                        autoComplete="off"
                                        returnKeyType="done"
                                    />
                                )}
                            </View>
                            {i >= locked && (
                                <IconButton
                                    label={t('pay.remove', {
                                        what: `${name} ${amount}`,
                                    })}
                                    onPress={() => removeTender(i - locked)}
                                >
                                    <X color={c.mutedForeground} size={20} />
                                </IconButton>
                            )}
                        </View>
                    );
                })}
            </Card>
        );

    const changeCard =
        paying || state.changeDue.minor === 0 ? null : (
            <Card>
                <Text variant="muted">{t('pay.changeIn')}</Text>
                <View style={styles.chips}>
                    {changeCurrencies.map((code) => (
                        <Chip
                            key={code}
                            label={code}
                            selected={code === changeCurrency}
                            onPress={() => setChangeCurrency(code)}
                        />
                    ))}
                </View>
                {state.change.given.map((part, i) => (
                    <View key={i} style={styles.line}>
                        <Text variant="label" style={styles.flex}>
                            {`${t('pay.changeGiven')} ${format(part)}`}
                        </Text>
                        <IconButton
                            label={t('pay.remove', { what: format(part) })}
                            onPress={() =>
                                setChangeGiven(
                                    changeGiven.filter((_, n) => n !== i),
                                )
                            }
                        >
                            <X color={c.mutedForeground} size={20} />
                        </IconButton>
                    </View>
                ))}
                {state.change.suggested !== null && (
                    <Text variant="display">
                        {t('pay.give', {
                            amount: format(state.change.suggested),
                        })}
                    </Text>
                )}
                {state.change.toWallet !== null && customerRow !== null && (
                    <View style={styles.line}>
                        <Text variant="display" style={styles.flex}>
                            {t('pay.toWallet', {
                                name: customerRow.name,
                                amount: format(state.change.toWallet),
                            })}
                        </Text>
                        <IconButton
                            label={t('pay.changeInCash')}
                            onPress={() => setRestToWallet(false)}
                        >
                            <X color={c.mutedForeground} size={20} />
                        </IconButton>
                    </View>
                )}
                {walletAllowed &&
                    !restToWallet &&
                    state.change.outstanding.minor > 0 && (
                        <Button
                            kind="outline"
                            label={t('pay.changeToWallet')}
                            onPress={() => {
                                setRestToWallet(true);
                                setEntry(null);
                            }}
                        />
                    )}
                {changeCurrencies.length > 1 && !restToWallet && (
                    <Button
                        kind="text"
                        label={t('pay.splitChange')}
                        onPress={() =>
                            setEntry(
                                entry?.for === 'change'
                                    ? null
                                    : { for: 'change', text: '' },
                            )
                        }
                    />
                )}
            </Card>
        );

    const keypad =
        active === null ? null : (
            <View style={styles.pad}>
                <AmountDisplay
                    label={t('pay.amountIn', { currency: entryCurrency })}
                    unit={entryCurrency}
                    text={active.text}
                />
                <AmountPad
                    decimal={fractionDigits(entryCurrency) > 0}
                    onKey={(key) =>
                        setEntry({
                            ...active,
                            text: pressKey(
                                (x, k) => typeKey(x, k, entryCurrency),
                                active.text,
                                key,
                            ),
                        })
                    }
                />
                <Button
                    kind="outline"
                    label={t('pay.add')}
                    disabled={entryAmount === null || entryAmount.minor <= 0}
                    onPress={addEntry}
                />
            </View>
        );

    const tenderInput = !paying ? null : (
        <Card>
            {methods.length === 0 ? (
                <Text variant="muted">{t('pay.noMethods')}</Text>
            ) : (
                <>
                    <Text variant="muted">{t('pay.currency')}</Text>
                    <View style={styles.chips}>
                        {currencies.map((code) => (
                            <Chip
                                key={code}
                                label={code}
                                selected={code === currency}
                                onPress={() => setCurrency(code)}
                                disabled={
                                    !methods.some((m) =>
                                        m.currencies.includes(code),
                                    )
                                }
                            />
                        ))}
                    </View>
                    <Text variant="muted">{t('pay.method')}</Text>
                    <MethodTiles
                        methods={methods}
                        currency={currency}
                        selectedId={method?.id ?? null}
                        onSelect={setMethodId}
                        priceText={(m) =>
                            methodPriceText(
                                methodPriceFor(
                                    priceRows,
                                    m.id,
                                    terms.currency,
                                    now,
                                ),
                            )
                        }
                    />
                    {method !== null && adjustment !== null && (
                        <Text
                            variant="label"
                            color={
                                adjustment.minor > 0
                                    ? tint.warning.foreground
                                    : tint.success.foreground
                            }
                        >
                            {adjustment.minor > 0
                                ? t('pay.surcharge', {
                                      method: methodName(
                                          method.key,
                                          method.name,
                                      ),
                                      amount: format(adjustment),
                                  })
                                : t('pay.discount', {
                                      method: methodName(
                                          method.key,
                                          method.name,
                                      ),
                                      amount: format(negated(adjustment)),
                                  })}
                        </Text>
                    )}
                    {fee !== null && fee.minor > 0 && (
                        <Text variant="muted">
                            {t('pay.fee', { amount: format(fee) })}
                        </Text>
                    )}
                    {method?.kind === 'account' && account !== null && (
                        <Text variant="muted">
                            {creditApprovedBy !== null
                                ? t('pay.accountApproved', {
                                      name:
                                          approvers.find(
                                              (a) => a.id === creditApprovedBy,
                                          )?.name ?? '',
                                  })
                                : t('pay.accountLeft', {
                                      amount: format(
                                          compare(
                                              onAccount,
                                              account.available,
                                          ) >= 0
                                              ? zero(currency)
                                              : minus(
                                                    account.available,
                                                    onAccount,
                                                ),
                                      ),
                                      when:
                                          creditBook.asOf === null
                                              ? t('wallet.notSynced')
                                              : when(creditBook.asOf),
                                  })}
                        </Text>
                    )}
                    {walletLeft !== null && (
                        <Text variant="muted">
                            {walletLeft.minor > 0
                                ? t('pay.walletLeft', {
                                      amount: format(walletLeft),
                                      when:
                                          wallet.asOf === null
                                              ? t('wallet.notSynced')
                                              : when(wallet.asOf),
                                  })
                                : t('pay.walletNone', { currency })}
                        </Text>
                    )}
                    <View style={styles.quick}>
                        {quick.map((amount, i) => (
                            <Button
                                key={`${amount.currency}${amount.minor}`}
                                kind="outline"
                                label={format(amount)}
                                style={[
                                    styles.quickButton,
                                    i === 0 && styles.exact,
                                ]}
                                onPress={() => addTender(amount)}
                            />
                        ))}
                    </View>
                    {!wide && (
                        <Button
                            kind="text"
                            label={
                                entry?.for === 'tender'
                                    ? t('pay.hideKeypad')
                                    : t('pay.otherAmount')
                            }
                            onPress={() =>
                                setEntry(
                                    entry?.for === 'tender'
                                        ? null
                                        : { for: 'tender', text: '' },
                                )
                            }
                        />
                    )}
                </>
            )}
        </Card>
    );

    // PAY-10: every tender whose method needs a reference has one before the sale completes.
    const missing = missingReferences(tenders)[0];
    const missingMethod =
        missing === undefined ? undefined : tenders[missing]?.method;
    const blocked =
        surchargeLines === null
            ? t('pay.noVatForSurcharge')
            : missingMethod === undefined
              ? exchange !== null && split === null
                  ? t('exchange.otherCurrency')
                  : null
              : t('pay.referenceNeeded', {
                    method: methodName(missingMethod.key, missingMethod.name),
                });
    // RET-04: the rest of the refund, when the credit is more than the new items.
    const backOwed =
        exchange !== null &&
        payingBack !== null &&
        (payingBack.rounding === null || referencesMissing(given));

    const payBackCard =
        exchange === null ||
        split === null ||
        split.toPayBack.minor === 0 ||
        payingBack === null ||
        backRates === null ? null : (
            <>
                <Card>
                    <Text variant="label">
                        {t('exchange.covered', {
                            amount: format(split.toPayBack),
                        })}
                    </Text>
                    <Text variant="muted">
                        {`${payingBack.rounding === null ? t('refund.owed') : t('refund.done')} ${format(payingBack.outstanding)}`}
                    </Text>
                </Card>
                <PayBackCard
                    saleCurrency={exchange.sale.currency}
                    rates={backRates}
                    usedCurrencies={exchange.parts.map((p) => p.currency)}
                    paying={payingBack}
                    given={given}
                    onChange={setGiven}
                />
            </>
        );

    const footer = (
        <View
            style={[
                styles.footer,
                { borderColor: c.border, backgroundColor: c.background },
            ]}
        >
            <ErrorText
                message={
                    blocked ??
                    error ??
                    state.problem ??
                    payingBack?.problem ??
                    null
                }
            />
            <Button
                label={
                    saving
                        ? t('pay.saving')
                        : exchange !== null
                          ? t('exchange.complete')
                          : t('pay.complete')
                }
                onPress={() => void complete()}
                disabled={
                    saving ||
                    state.completed === null ||
                    blocked !== null ||
                    backOwed
                }
            />
        </View>
    );

    return (
        <SafeAreaView
            style={styles.safe}
            edges={['top', 'bottom', 'left', 'right']}
        >
            <Sheet
                visible={overLimit !== null}
                title={t('approve.title')}
                onClose={() => setOverLimit(null)}
            >
                <ApprovalStep
                    reason={t('pay.accountOver', {
                        name: customerRow?.name ?? '',
                    })}
                    approvers={approvers.filter((a) =>
                        mayApproveCreditLimit(a.rights),
                    )}
                    onApproved={(id) => {
                        const amount = overLimit;
                        setCreditApprovedBy(id);
                        setOverLimit(null);

                        if (amount !== null) {
                            addTender(amount, true);
                        }
                    }}
                    onCancel={() => setOverLimit(null)}
                />
            </Sheet>
            <View style={styles.header}>
                <IconButton
                    label={t('common.back')}
                    onPress={() => router.back()}
                >
                    <ArrowLeft color={c.foreground} size={24} />
                </IconButton>
                <Text variant="title">{t('pay.title')}</Text>
            </View>
            {wide ? (
                <View style={styles.columns}>
                    <ScrollView contentContainerStyle={styles.column}>
                        {summary}
                        {tenderList}
                        {changeCard}
                        {payBackCard}
                    </ScrollView>
                    <ScrollView
                        style={[styles.side, { width: payPaneWidth(width) }]}
                        contentContainerStyle={styles.column}
                        keyboardShouldPersistTaps="handled"
                    >
                        {tenderInput}
                        {keypad}
                    </ScrollView>
                </View>
            ) : (
                <ScrollView
                    contentContainerStyle={styles.column}
                    keyboardShouldPersistTaps="handled"
                >
                    {summary}
                    {tenderList}
                    {tenderInput}
                    {changeCard}
                    {payBackCard}
                    {keypad}
                </ScrollView>
            )}
            {footer}
        </SafeAreaView>
    );
}

/** What matters now, large: the amount due, what is still to pay, or the change. */
function SummaryCard({
    state,
    due,
    hasTenders,
    others,
}: {
    state: PayState;
    due: Money;
    hasTenders: boolean;
    others: Money[];
}) {
    const paying = state.remaining.minor > 0;
    const label = paying
        ? hasTenders
            ? t('pay.remaining')
            : t('pay.due')
        : state.changeDue.minor > 0
          ? t('pay.change')
          : t('pay.paid');
    const amount = paying
        ? state.remaining
        : state.changeDue.minor > 0
          ? state.changeDue
          : state.total;

    return (
        <Card>
            <Text variant="muted">{label}</Text>
            <Text variant="display">{format(amount)}</Text>
            {others.length > 0 && (
                <Text variant="muted">
                    {others.map((m) => format(m)).join(' · ')}
                </Text>
            )}
            {(hasTenders || state.total.minor !== due.minor) && (
                <Text variant="muted">
                    {t('pay.total', { amount: format(state.total) })}
                </Text>
            )}
        </Card>
    );
}

const styles = StyleSheet.create({
    safe: { flex: 1 },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingHorizontal: spacing.sm,
        paddingVertical: spacing.xs,
    },
    columns: { flex: 1, flexDirection: 'row' },
    side: { flexGrow: 0 },
    column: {
        padding: spacing.lg,
        gap: spacing.md,
        flexGrow: 1,
    },
    flex: { flex: 1, gap: 2 },
    line: { flexDirection: 'row', alignItems: 'center', gap: spacing.md },
    // Wrapping rows: nothing on Pay scrolls sideways (ADR 0025 slice 4).
    chips: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: spacing.sm,
        paddingVertical: spacing.xxs,
    },
    quick: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
    quickButton: { flexBasis: '45%', flexGrow: 1 },
    exact: { flexBasis: '100%' },
    pad: { gap: spacing.md },
    footer: {
        padding: spacing.lg,
        gap: spacing.sm,
        borderTopWidth: StyleSheet.hairlineWidth,
    },
});
