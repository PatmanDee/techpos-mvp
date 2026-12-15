<?php

use Illuminate\Support\Str;

/*
| Helpers for shift tests (ADR 0034): a till's shift, counts and cash
| events as it uploads them. They read test()->shiftId and
| test()->ownerMembership.
*/

/**
 * One upload item, the way a till sends it.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function shiftItem(string $table, array $data, string $at): array
{
    $data['id'] ??= (string) Str::uuid7();

    return [
        'op' => 'PUT',
        'table' => $table,
        'id' => $data['id'],
        'data' => $data,
        'idempotency_key' => "{$table}:{$data['id']}",
        'device_ts' => $at,
    ];
}

/**
 * SHF-01: a shift opened at 08:00 with a float of USD 20.00 (one 20 note)
 * and ZAR 50.00 (one 50 note).
 *
 * @param  list<array{0: string, 1: int, 2: int}>  $float  Currency, note, how many.
 * @return list<array<string, mixed>>
 */
function shiftOpenItems(?string $shiftId = null, array $float = [['USD', 2000, 1], ['ZAR', 5000, 1]], string $at = '2026-11-27T08:00:00+02:00'): array
{
    $shiftId ??= test()->shiftId;

    return [
        shiftItem('shifts', ['id' => $shiftId, 'opened_by_membership_id' => test()->ownerMembership->id], $at),
        ...shiftCountItems('open', $float, shiftId: $shiftId, at: $at),
    ];
}

/**
 * A count (SHF-04, SHF-05) and its lines.
 *
 * @param  list<array{0: string, 1: int, 2: int}>  $lines  Currency, note, how many.
 * @param  array<string, mixed>  $count
 * @return list<array<string, mixed>>
 */
function shiftCountItems(string $kind, array $lines, array $count = [], ?string $shiftId = null, string $at = '2026-11-27T18:00:00+02:00'): array
{
    $countId = (string) Str::uuid7();

    return [
        shiftItem('shift_counts', [
            'id' => $countId,
            'shift_id' => $shiftId ?? test()->shiftId,
            'kind' => $kind,
            'membership_id' => test()->ownerMembership->id,
            ...$count,
        ], $at),
        ...array_map(fn (array $line, int $i): array => shiftItem('shift_count_lines', [
            'count_id' => $countId,
            'position' => $i + 1,
            'currency' => $line[0],
            'denomination_minor' => $line[1],
            'quantity' => $line[2],
            'loose' => false,
        ], $at), $lines, array_keys($lines)),
    ];
}

/**
 * SHF-02, SHF-04, SHF-10: a pay-in, pay-out, drop or no-sale.
 *
 * @param  array<string, mixed>  $event
 * @return list<array<string, mixed>>
 */
function cashEventItems(string $kind, array $event = [], string $at = '2026-11-27T12:00:00+02:00'): array
{
    return [shiftItem('cash_events', [
        'shift_id' => test()->shiftId,
        'kind' => $kind,
        'currency' => $kind === 'no_sale' ? null : 'USD',
        'amount_minor' => $kind === 'no_sale' ? null : 500,
        'reason' => $kind === 'no_sale' ? null : 'petty_cash',
        'membership_id' => test()->ownerMembership->id,
        ...$event,
    ], $at)];
}

/**
 * USD 9.50 of bread paid with a USD 10 note, change ZWG 20.00, in the shift.
 *
 * @return list<array<string, mixed>>
 */
function shiftSale(array $sale = []): array
{
    return saleItems(sale: ['shift_id' => test()->shiftId, ...$sale], line: ['id' => test()->saleLineId, 'item_id' => test()->variantId], saleId: test()->saleId);
}
