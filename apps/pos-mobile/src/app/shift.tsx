import { format, money, type Money } from '@pos/core';
import { router } from 'expo-router';
import { ArrowLeft } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import { Linking, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { parseAmount } from '../amount';
import { useApp } from '../app-state';
import { ApprovalStep } from '../components/ApprovalStep';
import { t, type MessageKey } from '../i18n';
import { waLink } from '../messages/messages';
import { saveCashEvent, openShift, saveCount } from '../shifts/save';
import {
    closeCheck,
    countedOf,
    countLines,
    expectedForUpload,
    isStale,
    mayApproveCashEvent,
    mayApproveVariance,
    mayCashEvent,
    mayRunShift,
    seesExpectedCash,
    shiftMessage,
    type CashCurrency,
} from '../shifts/shift';
import type { CashEventKind, CountLineRow } from '../shifts/sql';
import { useShift } from '../shifts/useShift';
import { spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import {
    Button,
    Card,
    Chip,
    ErrorText,
    Field,
    IconButton,
    Row,
    Text,
} from '../ui';
import { when } from '../when';

/**
 * SHF-01 to SHF-10, ADR 0034, ADR 0025 slice 17, behind TillShifts: the
 * till's shift. Open it by counting the float; pay cash in or out, take
 * cash to the safe, open the drawer without a sale; count mid-shift; close
 * with a blind count. A difference over the threshold needs a manager's
 * PIN and a reason; the summary opens WhatsApp with no number. Everything
 * is written on the phone and goes up when online; the server works the
 * cash out again and flags what does not add up, never refusing a count.
 */
type Mode =
    | { kind: 'home' }
    | { kind: 'count'; purpose: 'open' | 'mid' | 'close' }
    | { kind: 'cash'; event: CashEventKind }
    | {
          kind: 'approve-close';
          lines: CountLineRow[];
          over: string[];
      }
    | {
          kind: 'summary';
          rows: { expected: Money; counted: Money; variance: Money }[];
          openedAt: string;
          closedAt: string;
      };

const REASONS = [
    'petty_cash',
    'owner_withdrawal',
    'bank_deposit',
    'float_top_up',
    'other',
] as const;

const CASH_LABELS: Record<CashEventKind, MessageKey> = {
    pay_in: 'shift.cash.payIn',
    pay_out: 'shift.cash.payOut',
    drop: 'shift.cash.drop',
    no_sale: 'shift.cash.noSale',
};

export default function ShiftScreen() {
    const { c } = useTheme();
    const { db, session, cashier } = useApp();
    const { rights, approvers } = useTill();
    const { shift, currencies, expected } = useShift();
    const [mode, setMode] = useState<Mode>({ kind: 'home' });
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const back = (): void => {
        if (mode.kind !== 'home' && mode.kind !== 'summary') {
            setMode({ kind: 'home' });
            setError(null);

            return;
        }

        if (router.canGoBack()) {
            router.back();
        } else {
            router.replace('/more');
        }
    };

    const fail = (e: unknown): void =>
        setError(e instanceof Error ? e.message : String(e));

    if (session === null || cashier === null) {
        return null;
    }

    const counted = async (lines: CountLineRow[]): Promise<void> => {
        if (mode.kind !== 'count') {
            return;
        }

        try {
            if (mode.purpose === 'open') {
                await openShift(db, session, cashier.membershipId, lines);
                setMode({ kind: 'home' });

                return;
            }

            if (shift === null) {
                return;
            }

            if (mode.purpose === 'mid') {
                await saveCount(db, session, {
                    shiftId: shift.id,
                    kind: 'mid',
                    membershipId: cashier.membershipId,
                    approvedBy: null,
                    reason: null,
                    expected: expectedForUpload(expected),
                    lines,
                });
                setNotice(t('shift.count.saved'));
                setMode({ kind: 'home' });

                return;
            }

            const check = closeCheck(
                countedOf(lines),
                expected,
                new Map(currencies.map((cur) => [cur.code, cur.threshold])),
            );

            if (check.over.length > 0) {
                setMode({ kind: 'approve-close', lines, over: check.over });

                return;
            }

            await close(lines, null, null);
        } catch (e) {
            fail(e);
        }
    };

    const close = async (
        lines: CountLineRow[],
        approvedBy: string | null,
        reason: string | null,
    ): Promise<void> => {
        if (shift === null) {
            return;
        }

        await saveCount(db, session, {
            shiftId: shift.id,
            kind: 'close',
            membershipId: cashier.membershipId,
            approvedBy,
            reason,
            expected: expectedForUpload(expected),
            lines,
        });

        const counted = countedOf(lines);
        const { variances } = closeCheck(counted, expected, new Map());
        const of = (list: Money[], code: string): Money =>
            list.find((m) => m.currency === code) ?? money(code, 0);

        setMode({
            kind: 'summary',
            openedAt: when(shift.openedAt),
            closedAt: when(new Date()),
            rows: variances.map((variance) => ({
                expected: of(expected, variance.currency),
                counted: of(counted, variance.currency),
                variance,
            })),
        });
    };

    return (
        <SafeAreaView style={styles.flex}>
            <View style={styles.header}>
                <IconButton label={t('common.back')} onPress={back}>
                    <ArrowLeft color={c.foreground} size={22} />
                </IconButton>
                <Text variant="title">{t('shift.title')}</Text>
            </View>
            <ScrollView contentContainerStyle={styles.screen}>
                <ErrorText message={error} />
                {mode.kind === 'home' && (
                    <Home
                        notice={notice}
                        onCount={(purpose) => {
                            setNotice(null);
                            setMode({ kind: 'count', purpose });
                        }}
                        onCash={(event) => {
                            setNotice(null);
                            setMode({ kind: 'cash', event });
                        }}
                    />
                )}
                {mode.kind === 'count' && (
                    <CountForm
                        currencies={currencies}
                        purpose={mode.purpose}
                        expected={
                            mode.purpose !== 'open' && seesExpectedCash(rights)
                                ? expected
                                : null
                        }
                        onSave={(lines) => void counted(lines)}
                    />
                )}
                {mode.kind === 'cash' && shift !== null && (
                    <CashForm
                        event={mode.event}
                        currencies={currencies}
                        onSave={async (entry, approvedBy) => {
                            try {
                                await saveCashEvent(db, session, {
                                    ...entry,
                                    shiftId: shift.id,
                                    kind: mode.event,
                                    membershipId: cashier.membershipId,
                                    approvedBy,
                                });
                                setNotice(
                                    t(
                                        mode.event === 'no_sale'
                                            ? 'shift.cash.noSale.done'
                                            : 'shift.cash.saved',
                                    ),
                                );
                                setMode({ kind: 'home' });
                            } catch (e) {
                                fail(e);
                            }
                        }}
                        allowed={mayCashEvent(rights, mode.event)}
                        approvers={approvers.filter((a) =>
                            mayApproveCashEvent(a.rights, mode.event),
                        )}
                    />
                )}
                {mode.kind === 'approve-close' && (
                    <CloseApproval
                        over={mode.over}
                        approvers={approvers.filter((a) =>
                            mayApproveVariance(a.rights),
                        )}
                        onApproved={(by, reason) =>
                            void close(mode.lines, by, reason).catch(fail)
                        }
                        onCancel={() => setMode({ kind: 'home' })}
                    />
                )}
                {mode.kind === 'summary' && (
                    <Summary
                        rows={mode.rows}
                        openedAt={mode.openedAt}
                        closedAt={mode.closedAt}
                        till={session.device.name}
                        onDone={() => router.replace('/sell')}
                    />
                )}
            </ScrollView>
        </SafeAreaView>
    );
}

function Home({
    notice,
    onCount,
    onCash,
}: {
    notice: string | null;
    onCount: (purpose: 'open' | 'mid' | 'close') => void;
    onCash: (event: CashEventKind) => void;
}) {
    const { rights } = useTill();
    const { shift, expected } = useShift();
    const may = mayRunShift(rights);

    if (shift === null) {
        return (
            <Card>
                <Text variant="heading">{t('shift.none')}</Text>
                <Text variant="muted">
                    {may ? t('shift.none.hint') : t('shift.notAllowed')}
                </Text>
                {may && (
                    <Button
                        label={t('shift.open')}
                        onPress={() => onCount('open')}
                    />
                )}
            </Card>
        );
    }

    return (
        <>
            <Card>
                <Text variant="heading">
                    {t('shift.openedAt', { time: when(shift.openedAt) })}
                </Text>
                {isStale(shift.openedAt, new Date()) && (
                    <ErrorText
                        message={t('shift.stale', {
                            time: when(shift.openedAt),
                        })}
                    />
                )}
                {notice !== null && <Text variant="muted">{notice}</Text>}
                {seesExpectedCash(rights) &&
                    expected.map((amount) => (
                        <Text key={amount.currency}>
                            {t('shift.count.expected', {
                                amount: format(amount),
                            })}
                        </Text>
                    ))}
            </Card>
            <Card>
                <Row>
                    {(['pay_in', 'pay_out', 'drop', 'no_sale'] as const).map(
                        (event) => (
                            <Chip
                                key={event}
                                label={t(CASH_LABELS[event])}
                                selected={false}
                                onPress={() => onCash(event)}
                            />
                        ),
                    )}
                </Row>
            </Card>
            {may && (
                <Card>
                    <Button
                        kind="outline"
                        label={t('shift.count.mid')}
                        onPress={() => onCount('mid')}
                    />
                    <Button
                        label={t('shift.count.close')}
                        onPress={() => onCount('close')}
                    />
                </Card>
            )}
        </>
    );
}

/** SHF-05: a count by notes and coins; blind unless the person sees the expected cash. */
function CountForm({
    currencies,
    purpose,
    expected,
    onSave,
}: {
    currencies: CashCurrency[];
    purpose: 'open' | 'mid' | 'close';
    expected: Money[] | null;
    onSave: (lines: CountLineRow[]) => void;
}) {
    const [typed, setTyped] = useState<Record<string, Record<number, string>>>(
        {},
    );
    const [error, setError] = useState<string | null>(null);

    const lines = useMemo((): CountLineRow[] | null => {
        try {
            return countLines(
                currencies.map((cur) => ({
                    code: cur.code,
                    quantities: typed[cur.code] ?? {},
                })),
            );
        } catch {
            return null;
        }
    }, [currencies, typed]);
    const totals = lines === null ? [] : countedOf(lines);

    const save = (): void => {
        if (lines === null) {
            setError(t('shift.count.invalid'));

            return;
        }

        // A currency with nothing typed is counted as none.
        const zeros = currencies
            .filter((cur) => !lines.some((l) => l.currency === cur.code))
            .flatMap((cur) =>
                cur.denominations.length === 0
                    ? []
                    : [
                          {
                              currency: cur.code,
                              denomination_minor: cur
                                  .denominations[0] as number,
                              quantity: 0,
                          },
                      ],
            );

        onSave([...lines, ...zeros]);
    };

    return (
        <>
            <Card>
                <Text variant="heading">
                    {t(
                        purpose === 'open'
                            ? 'shift.float.title'
                            : purpose === 'close'
                              ? 'shift.count.close'
                              : 'shift.count.title',
                    )}
                </Text>
                <Text variant="muted">
                    {t(
                        purpose === 'open'
                            ? 'shift.float.hint'
                            : 'shift.count.blind',
                    )}
                </Text>
            </Card>
            {currencies.map((cur) => (
                <Card key={cur.code}>
                    <Text variant="heading">{cur.code}</Text>
                    <View style={styles.grid}>
                        {cur.denominations.map((minor) => (
                            <View key={minor} style={styles.cell}>
                                <Field
                                    label={format(money(cur.code, minor))}
                                    inputMode="numeric"
                                    keyboardType="number-pad"
                                    value={typed[cur.code]?.[minor] ?? ''}
                                    onChangeText={(text) =>
                                        setTyped((now) => ({
                                            ...now,
                                            [cur.code]: {
                                                ...now[cur.code],
                                                [minor]: text,
                                            },
                                        }))
                                    }
                                />
                            </View>
                        ))}
                    </View>
                    <Text variant="label">
                        {t('shift.count.total', {
                            amount: format(
                                totals.find((m) => m.currency === cur.code) ??
                                    money(cur.code, 0),
                            ),
                        })}
                    </Text>
                    {expected !== null && (
                        <Text variant="muted">
                            {t('shift.count.expected', {
                                amount: format(
                                    expected.find(
                                        (m) => m.currency === cur.code,
                                    ) ?? money(cur.code, 0),
                                ),
                            })}
                        </Text>
                    )}
                </Card>
            ))}
            <ErrorText message={error} />
            <Button
                label={t(
                    purpose === 'close'
                        ? 'shift.close.confirm'
                        : purpose === 'open'
                          ? 'shift.open'
                          : 'shift.count.save',
                )}
                onPress={save}
            />
        </>
    );
}

/** SHF-02, SHF-04, SHF-10: cash in or out of the drawer, or opening it. */
function CashForm({
    event,
    currencies,
    allowed,
    approvers,
    onSave,
}: {
    event: CashEventKind;
    currencies: CashCurrency[];
    allowed: boolean;
    approvers: ReturnType<typeof useTill>['approvers'];
    onSave: (
        entry: {
            currency: string | null;
            amountMinor: number | null;
            reason: string | null;
            note: string | null;
        },
        approvedBy: string | null,
    ) => Promise<void>;
}) {
    const [currency, setCurrency] = useState(currencies[0]?.code ?? 'USD');
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState<(typeof REASONS)[number]>(
        event === 'pay_in' ? 'float_top_up' : 'petty_cash',
    );
    const [note, setNote] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [approving, setApproving] = useState(false);
    const moves = event !== 'no_sale';
    const hasReason = event === 'pay_in' || event === 'pay_out';
    const parsed = moves ? parseAmount(amount, currency) : null;

    const entry = {
        currency: moves ? currency : null,
        amountMinor: parsed?.minor ?? null,
        reason: hasReason ? reason : null,
        note: note.trim() === '' ? null : note.trim().slice(0, 255),
    };

    const submit = (): void => {
        if (moves && (parsed === null || parsed.minor <= 0)) {
            setError(t('shift.cash.amount.invalid'));

            return;
        }

        if (hasReason && reason === 'other' && entry.note === null) {
            setError(t('shift.cash.note.required'));

            return;
        }

        if (!allowed) {
            setApproving(true);

            return;
        }

        void onSave(entry, null);
    };

    if (approving) {
        return (
            <ApprovalStep
                reason={t(`shift.cash.approval.${event}`, {
                    amount: parsed === null ? '' : format(parsed),
                })}
                approvers={approvers}
                onApproved={(id) => void onSave(entry, id)}
                onCancel={() => setApproving(false)}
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
            {hasReason && (
                <>
                    <Text variant="label">{t('shift.cash.reason')}</Text>
                    <Row>
                        {REASONS.map((r) => (
                            <Chip
                                key={r}
                                label={t(`shift.reason.${r}`)}
                                selected={reason === r}
                                onPress={() => setReason(r)}
                            />
                        ))}
                    </Row>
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

/** SHF-07: a manager approves a difference over the threshold, with a reason. */
function CloseApproval({
    over,
    approvers,
    onApproved,
    onCancel,
}: {
    over: string[];
    approvers: ReturnType<typeof useTill>['approvers'];
    onApproved: (membershipId: string, reason: string) => void;
    onCancel: () => void;
}) {
    const [reason, setReason] = useState('');
    const [asking, setAsking] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (asking) {
        return (
            <ApprovalStep
                reason={t('shift.close.approval')}
                approvers={approvers}
                onApproved={(id) => onApproved(id, reason.trim().slice(0, 255))}
                onCancel={() => setAsking(false)}
            />
        );
    }

    return (
        <Card>
            <Text>
                {t('shift.close.over', { currencies: over.join(', ') })}
            </Text>
            <Field
                label={t('shift.close.reason')}
                value={reason}
                maxLength={255}
                onChangeText={setReason}
            />
            <ErrorText message={error} />
            <Button
                label={t('approve.title')}
                onPress={() => {
                    if (reason.trim() === '') {
                        setError(t('shift.close.reason.required'));

                        return;
                    }

                    setAsking(true);
                }}
            />
            <Button kind="text" label={t('common.back')} onPress={onCancel} />
        </Card>
    );
}

/** SHF-08: the close summed up, to send on WhatsApp to whoever the cashier chooses. */
function Summary({
    rows,
    openedAt,
    closedAt,
    till,
    onDone,
}: {
    rows: { expected: Money; counted: Money; variance: Money }[];
    openedAt: string;
    closedAt: string;
    till: string;
    onDone: () => void;
}) {
    const [error, setError] = useState<string | null>(null);
    const text = shiftMessage({ till, openedAt, closedAt, rows });

    return (
        <Card>
            <Text variant="heading">{t('shift.summary.title')}</Text>
            {rows.map((row) => (
                <View key={row.expected.currency} style={styles.summaryRow}>
                    <Text variant="label">{row.expected.currency}</Text>
                    <Text>
                        {t('shift.summary.expected')}: {format(row.expected)}
                    </Text>
                    <Text>
                        {t('shift.summary.counted')}: {format(row.counted)}
                    </Text>
                    <Text variant="label">
                        {t('shift.summary.variance')}: {format(row.variance)}
                    </Text>
                </View>
            ))}
            <ErrorText message={error} />
            <Button
                kind="outline"
                label={t('shift.summary.whatsapp')}
                onPress={() =>
                    void Linking.openURL(waLink('', text)).catch(() =>
                        setError(t('receipt.sendFailed')),
                    )
                }
            />
            <Button label={t('shift.summary.done')} onPress={onDone} />
        </Card>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        padding: spacing.md,
    },
    screen: { padding: spacing.md, gap: spacing.md },
    grid: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
    cell: { width: 104 },
    summaryRow: { gap: spacing.xs },
});
