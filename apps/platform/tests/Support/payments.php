<?php

use App\Domain\Payments\Models\CheckedTender;
use App\Domain\Payments\Models\PaymentCheck;
use App\Domain\Payments\Models\PaymentCheckState;
use App\Domain\Tenancy\Models\Business;
use App\Features\PaymentChecks;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Helpers for payment checks (ADR 0036).
*/

function turnOnPaymentChecks(Business $business, bool $on = true): void
{
    inBusiness($business, fn () => $on
        ? Feature::for($business)->activate(PaymentChecks::class)
        : Feature::for($business)->deactivate(PaymentChecks::class));
}

/**
 * A sale of USD 9.50 paid exactly with one electronic tender, as a till
 * uploads it.
 *
 * @return list<array<string, mixed>>
 */
function electronicSale(?string $reference, array $sale = [], array $tender = []): array
{
    static $number = 100;
    $number++;

    $items = saleItems(
        sale: ['receipt_number' => "HRE1-POS1-{$number}", ...$sale],
        tender: ['kind' => 'electronic', 'method' => 'ecocash', 'amount_minor' => 950, 'in_sale_currency_minor' => 950, 'reference' => $reference, ...$tender],
        saleId: $sale['id'] ?? null,
    );

    return array_values(array_filter($items, fn (array $item): bool => $item['table'] !== 'sale_change_parts'));
}

/**
 * A payment of USD 7.00 on account, taken at the till.
 *
 * @return array<string, mixed>
 */
function electronicAccountPayment(?string $reference, array $data = []): array
{
    $id = $data['id'] ?? (string) Str::uuid7();

    return [
        'op' => 'PUT', 'table' => 'account_payments', 'id' => $id, 'idempotency_key' => "account_payments:{$id}", 'device_ts' => '2026-11-27T15:00:00+02:00',
        'data' => [
            'id' => $id, 'customer_id' => (string) Str::uuid7(), 'payment_method_id' => null, 'method' => 'ecocash', 'currency' => 'USD',
            'amount_minor' => 700, 'rate' => '1', 'account_currency' => 'USD', 'account_minor' => 700, 'account_rate' => '1',
            'reference' => $reference, 'membership_id' => test()->ownerMembership->id, ...$data,
        ],
    ];
}

/**
 * Every decision as [result, reason], oldest first.
 *
 * @return list<array{0: string, 1: string}>
 */
function paymentDecisions(Business $business): array
{
    return inBusiness($business, fn () => array_values(PaymentCheck::query()->orderBy('id')->get()
        ->map(fn (PaymentCheck $c): array => [$c->result->value, $c->reason])->all()));
}

/** The result in force for a tender, or null for unverified. */
function paymentResult(Business $business, string $tenderId): ?string
{
    return inBusiness($business, fn () => PaymentCheckState::query()->where('tender_id', $tenderId)->first()?->result->value);
}

/** @return list<string> */
function reusedTenders(Business $business): array
{
    return inBusiness($business, fn () => CheckedTender::list()->where('reused', true)->get()->pluck('id')->sort()->values()->all());
}
