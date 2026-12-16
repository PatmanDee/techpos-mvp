<?php

namespace App\Domain\Sync\Actions;

use App\Domain\Credit\Actions\RecordAccountEntries;
use App\Domain\Credit\Actions\RecordTillAccountPayment;
use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Customers\Actions\RecordTillCustomer;
use App\Domain\Customers\Models\Customer;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceState;
use App\Domain\Messaging\MessageStatus;
use App\Domain\Sales\Actions\AuditSaleApprovals;
use App\Domain\Sales\Actions\IngestReversals;
use App\Domain\Sales\Actions\LinkExchanges;
use App\Domain\Sales\CheckNegativeStock;
use App\Domain\Sales\CheckSale;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sales\SaleFlagReason;
use App\Domain\Shifts\Actions\RecordShiftActivity;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftCount;
use App\Domain\Stock\Actions\AdjustStock;
use App\Domain\Stock\Actions\RunStockCount;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\Data\TillAdjustmentData;
use App\Domain\Stock\Data\TillAdjustmentLineData;
use App\Domain\Stock\Data\TillCountEntryData;
use App\Domain\Sync\Data\UploadResult;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Sync\SyncTable;
use App\Domain\Sync\UploadRefusal;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tickets\Actions\RecordTicket;
use App\Domain\Wallet\Actions\RecordWalletEntries;
use App\Features\TillShifts;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Applies one upload from a device (spec 9.3, ADR 0006, ADR 0012).
 *
 * - The whole upload is one transaction; each item has its own savepoint.
 * - A repeated idempotency key returns the result stored the first time.
 * - Append-only tables take PUT only. Refused items are kept with their raw
 *   payload and logged as client defects, never silently dropped.
 * - Sales are stored as the device recorded them, then recomputed with the
 *   money kernel; any difference becomes a flag for the owner (LPV-07).
 *   Price overrides and approved discounts are written to the audit log
 *   (ADR 0025).
 * - A suspended business's uploads are still stored: a sale made after the
 *   suspension began is flagged, never refused (ADR 0016).
 * - Refunds and voids point at their sale by id and are never refused for
 *   it; they are checked, flagged and audited like sales, and the server
 *   writes the stock and cash movements of sales, refunds and voids
 *   (ADR 0026).
 * - A till's stock adjustment arrives with its lines and is written through
 *   AdjustStock and the stock ledger, flagged but never refused for what it
 *   says (ADR 0027 part 8). In block mode a sale that took stock below zero
 *   is flagged (POS-09).
 * - An exchange's refund and new sale are linked by their exchange credit
 *   and checked against each other once both are stored; what does not
 *   match is flagged (RET-04, ADR 0026 part 9).
 * - A till's stock count entry is written through RunStockCount::fromTill:
 *   stored and flagged when it cannot count, refused only when the business
 *   has no such count (ADR 0029 part 4b).
 * - An open ticket and its versions are written through RecordTicket: a
 *   version is refused only for a ticket the business does not have, and
 *   flagged when it arrives after the ticket closed, was saved from the
 *   same version twice, or deletes without approval (ADR 0030).
 */
final readonly class ProcessUpload
{
    public function __construct(
        private CheckSale $checkSale,
        private AuditSaleApprovals $auditApprovals,
        private Entitlements $entitlements,
        private IngestReversals $reversals,
        private AdjustStock $adjustStock,
        private CheckNegativeStock $negativeStock,
        private RecordWalletEntries $wallet,
        private RecordAccountEntries $credit,
        private RunStockCount $counts,
        private LinkExchanges $exchanges,
        private RecordTicket $tickets,
        private RecordTillCustomer $customers,
        private RecordShiftActivity $shifts,
        private RecordTillAccountPayment $payments,
    ) {}

    /**
     * @param  list<mixed>  $items  Raw items, in the order the device wrote them.
     */
    public function handle(Device $device, array $items): UploadResult
    {
        $licence = $this->entitlements->state($device->business_id);

        return DB::transaction(function () use ($device, $items, $licence): UploadResult {
            /** @var array<int, array{row_id: string|null, status: string, reason: string|null, flags: list<string>}> $results */
            $results = [];
            /** @var array<int, array{key: string|null, envelope: array<string, mixed>}> $toRecord */
            $toRecord = [];
            /** @var array<string, int> $firstIndexForKey */
            $firstIndexForKey = [];
            /** @var array<int, array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}> $toApply */
            $toApply = [];

            foreach ($items as $index => $raw) {
                $envelope = $this->envelope($raw);
                $key = $this->idempotencyKey($envelope);

                if ($key !== null && isset($firstIndexForKey[$key])) {
                    continue; // Same key twice in one upload: answered with the first.
                }

                if ($key !== null) {
                    $firstIndexForKey[$key] = $index;
                    $stored = SyncUploadItem::query()->where('idempotency_key', $key)->first();

                    if ($stored !== null) {
                        $results[$index] = [
                            'row_id' => $stored->row_id,
                            'status' => $stored->status,
                            'reason' => $stored->reason,
                            'flags' => $stored->flags,
                        ];

                        continue;
                    }
                }

                $toRecord[$index] = ['key' => $key, 'envelope' => $envelope];
                $checked = $this->checkEnvelope($envelope, $key);

                if ($checked instanceof UploadRefusal) {
                    $results[$index] = $this->refused($device, $envelope, $checked);
                } else {
                    $toApply[$index] = $checked;
                }
            }

            /** @var array<int, list<string>> $newSales Writer-detected flags of each sale stored now, by item index */
            $newSales = [];
            /** @var array<int, array{table: SyncTable, flags: list<string>}> $newReversals Refunds and voids stored now */
            $newReversals = [];
            /** @var array<int, SyncTable> $newShiftRows Shifts, counts and cash events stored now (ADR 0034) */
            $newShiftRows = [];
            /** @var list<int> $newPayments Account payments taken on the till, stored now (ADR 0034 slice 4c) */
            $newPayments = [];

            /** @var array<int, array{id: string, data: array<string, mixed>, at: CarbonImmutable}> $adjustments Till stock adjustments, by item index */
            $adjustments = [];
            /** @var array<int, array{id: string, data: array<string, mixed>}> $adjustmentLines */
            $adjustmentLines = [];

            foreach ($this->inApplyOrder($toApply) as $index => $item) {
                if ($item['table']->isTicket()) {
                    $outcome = $this->ticket($device, $item);
                    $results[$index] = $outcome instanceof UploadRefusal
                        ? $this->refused($device, $toRecord[$index]['envelope'], $outcome)
                        : ['row_id' => $item['id'], 'status' => SyncUploadItem::APPLIED, 'reason' => null, 'flags' => $outcome];

                    continue;
                }

                if ($item['table']->isCustomer()) {
                    $outcome = $this->customer($device, $item);
                    $results[$index] = $outcome instanceof UploadRefusal
                        ? $this->refused($device, $toRecord[$index]['envelope'], $outcome)
                        : ['row_id' => $item['id'], 'status' => SyncUploadItem::APPLIED, 'reason' => null, 'flags' => $outcome];

                    continue;
                }

                if ($item['table']->isStockCountEntry()) {
                    $outcome = $this->countEntry($device, $item);
                    $results[$index] = $outcome instanceof UploadRefusal
                        ? $this->refused($device, $toRecord[$index]['envelope'], $outcome)
                        : $outcome;

                    continue;
                }

                if ($item['table']->isStockAdjustment()) {
                    $checked = $this->checkAdjustmentRow($item);

                    if ($checked instanceof UploadRefusal) {
                        $results[$index] = $this->refused($device, $toRecord[$index]['envelope'], $checked);
                    } elseif ($item['table'] === SyncTable::StockAdjustments) {
                        $adjustments[$index] = ['id' => $item['id'], 'data' => $checked, 'at' => $item['at']];
                    } else {
                        $adjustmentLines[$index] = ['id' => $item['id'], 'data' => $checked];
                    }

                    continue;
                }

                $outcome = $this->apply($device, $item);

                if ($outcome instanceof UploadRefusal) {
                    $results[$index] = $this->refused($device, $toRecord[$index]['envelope'], $outcome);

                    continue;
                }

                $results[$index] = ['row_id' => $item['id'], 'status' => SyncUploadItem::APPLIED, 'reason' => null, 'flags' => []];

                if ($item['table'] === SyncTable::Sales) {
                    $newSales[$index] = $outcome;
                } elseif ($item['table'] === SyncTable::Refunds || $item['table'] === SyncTable::SaleVoids) {
                    $newReversals[$index] = ['table' => $item['table'], 'flags' => $outcome];
                } elseif ($item['table']->isShiftRecord()) {
                    $newShiftRows[$index] = $item['table'];
                } elseif ($item['table'] === SyncTable::AccountPayments) {
                    $newPayments[] = $index;
                }
            }

            foreach ($this->adjust($device, $adjustments, $adjustmentLines) as $index => $outcome) {
                $results[$index] = $outcome instanceof UploadRefusal
                    ? $this->refused($device, $toRecord[$index]['envelope'], $outcome)
                    : $outcome;
            }

            $reversalIds = array_values(array_filter(array_map(fn (int $i): ?string => $results[$i]['row_id'] ?? null, array_keys($newReversals))));

            // Only now are each new sale's lines, tenders and change in place.
            foreach ($newSales as $index => $writerFlags) {
                $result = $results[$index] ?? null;

                if ($result !== null && $result['row_id'] !== null) {
                    $result['flags'] = $this->flagSale($result['row_id'], $writerFlags, $licence);
                    $results[$index] = $result;
                    $sale = Sale::query()->findOrFail($result['row_id']);
                    $result['flags'] = [...$result['flags'], ...$this->flagWallet($sale)];
                    $results[$index] = $result;
                    $this->reversals->afterSale($sale, $reversalIds);
                    $result['flags'] = [...$result['flags'], ...$this->flagNegativeStock($sale)];
                    $results[$index] = $result;
                }
            }

            // Then refunds and voids, in the device's order, each against its
            // sale if the server has it.
            foreach ($newReversals as $index => ['table' => $table, 'flags' => $writerFlags]) {
                $result = $results[$index] ?? null;

                if ($result !== null && $result['row_id'] !== null) {
                    $result['flags'] = $table === SyncTable::Refunds
                        ? $this->reversals->refund($result['row_id'], $writerFlags)
                        : $this->reversals->void($result['row_id'], $writerFlags);
                    $results[$index] = $result;
                }
            }

            // CRD-03, ADR 0034 slice 4c: payments taken on the till, before the
            // shift counts, so a close sees their cash.
            foreach ($newPayments as $index) {
                $result = $results[$index] ?? null;

                if ($result !== null && $result['row_id'] !== null) {
                    $result['flags'] = $this->payments->handle(AccountPayment::query()->findOrFail($result['row_id']));
                    $results[$index] = $result;
                }
            }

            // ADR 0034: shifts, then cash events, then counts, now that every
            // sale's, refund's and void's cash movements are written, so a
            // close sees the whole drawer.
            foreach ([SyncTable::Shifts, SyncTable::CashEvents, SyncTable::ShiftCounts] as $shiftTable) {
                foreach (array_keys($newShiftRows, $shiftTable, true) as $index) {
                    $result = $results[$index] ?? null;

                    if ($result !== null && $result['row_id'] !== null) {
                        $result['flags'] = $this->shiftActivity($shiftTable, $result['row_id']);
                        $results[$index] = $result;
                    }
                }
            }

            // Last, exchanges (RET-04): each half against the other, now that
            // both of a till's exchange are stored.
            $linked = $this->exchanges->handle(
                $this->storedIds($results, array_keys($newSales)),
                $this->storedIds($results, array_keys(array_filter($newReversals, fn (array $r): bool => $r['table'] === SyncTable::Refunds))),
            );

            foreach ([...array_keys($newSales), ...array_keys($newReversals)] as $index) {
                $result = $results[$index] ?? null;

                if ($result !== null && $result['row_id'] !== null && isset($linked[$result['row_id']])) {
                    $result['flags'] = [...$result['flags'], ...$linked[$result['row_id']]];
                    $results[$index] = $result;
                }
            }

            foreach ($toRecord as $index => ['key' => $key, 'envelope' => $envelope]) {
                $this->record($device, $key, $envelope, $results[$index]);
            }

            $device->forceFill(['last_sync_at' => now()])->save();

            return $this->answer($items, $results);
        });
    }

    /**
     * @param  array<int, array{row_id: string|null, status: string, reason: string|null, flags: list<string>}>  $results
     * @param  list<int>  $indexes
     * @return list<string>
     */
    private function storedIds(array $results, array $indexes): array
    {
        return array_values(array_filter(array_map(fn (int $i): ?string => $results[$i]['row_id'] ?? null, $indexes)));
    }

    /**
     * An item as a map of its fields. Anything else is kept whole under
     * "value", so it can still be stored and inspected.
     *
     * @return array<string, mixed>
     */
    private function envelope(mixed $raw): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            return ['value' => $raw];
        }

        $envelope = [];

        foreach ($raw as $field => $value) {
            $envelope[(string) $field] = $value;
        }

        return $envelope;
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    private function idempotencyKey(array $envelope): ?string
    {
        $key = $envelope['idempotency_key'] ?? null;

        return is_string($key) && $key !== '' && strlen($key) <= 128 ? $key : null;
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}|UploadRefusal
     */
    private function checkEnvelope(array $envelope, ?string $key): array|UploadRefusal
    {
        $op = $envelope['op'] ?? null;
        $id = $envelope['id'] ?? null;
        $at = $envelope['device_ts'] ?? null;
        $data = $envelope['data'] ?? null;

        if ($key === null || ! in_array($op, ['PUT', 'PATCH', 'DELETE'], true) || ! is_string($id) || ! Str::isUuid($id)
            || ! is_string($at) || ($deviceTime = $this->parseTime($at)) === null) {
            return UploadRefusal::Invalid;
        }

        $table = is_string($envelope['table'] ?? null) ? SyncTable::tryFrom($envelope['table']) : null;

        if ($table === null) {
            return UploadRefusal::UnknownTable;
        }

        if ($op !== 'PUT' && $table->isAppendOnly()) {
            return UploadRefusal::AppendOnly;
        }

        if (! is_array($data) || array_is_list($data) && $data !== []) {
            return UploadRefusal::Invalid;
        }

        /** @var array<string, mixed> $data */
        return ['table' => $table, 'id' => $id, 'data' => $data, 'at' => $deviceTime];
    }

    private function parseTime(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }

        try {
            // UTC: Eloquent stores a datetime without its offset.
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Sales first, then everything that belongs to them; otherwise the
     * device's order.
     *
     * @param  array<int, array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}>  $items
     * @return array<int, array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}>
     */
    private function inApplyOrder(array $items): array
    {
        uksort($items, fn (int $a, int $b): int => [$items[$a]['table']->priority(), $a] <=> [$items[$b]['table']->priority(), $b]);

        return $items;
    }

    /**
     * Stores one row.
     *
     * @param  array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}  $item
     * @return list<string>|UploadRefusal For a sale, refund or void, the flags found while storing it.
     */
    private function apply(Device $device, array $item): array|UploadRefusal
    {
        $table = $item['table'];
        $model = $table->model();

        $validator = Validator::make($item['data'], $table->rules());

        if ($validator->fails()) {
            Log::info('sync.invalid_row', ['table' => $table->value, 'id' => $item['id'], 'errors' => $validator->errors()->toArray()]);

            return UploadRefusal::Invalid;
        }

        if ($model::query()->whereKey($item['id'])->exists()) {
            return UploadRefusal::DuplicateId;
        }

        /** @var array<string, mixed> $attributes */
        $attributes = $validator->validated();
        $flags = [];

        if ($table->belongsToSale() && ! Sale::query()->whereKey($attributes['sale_id'])->exists()) {
            return UploadRefusal::UnknownSale;
        }

        if ($table->belongsToRefund() && ! Refund::query()->whereKey($attributes['refund_id'])->exists()) {
            return UploadRefusal::UnknownRefund;
        }

        if ($table->belongsToShiftCount() && ! ShiftCount::query()->whereKey($attributes['count_id'])->exists()) {
            return UploadRefusal::UnknownShiftCount;
        }

        if ($table->isShiftRecord()) {
            $attributes += [
                'store_id' => $device->store_id,
                'device_id' => $device->id,
                'device_created_at' => $item['at'],
            ];
        }

        // ADR 0034: once shifts are on, a sale belongs to one. Kept, flagged.
        if ($table === SyncTable::Sales && ($attributes['shift_id'] ?? null) === null
            && Feature::for(Business::query()->findOrFail($device->business_id))->active(TillShifts::class)) {
            $flags[] = SaleFlagReason::NoShift->value;
        }

        if ($table->isTillRecord()) {
            $attributes += [
                'store_id' => $device->store_id,
                'device_id' => $device->id,
                'device_created_at' => $item['at'],
            ];

            // Only a recovery token gets a retired till this far (RecoverDevice).
            if (! $device->isActive()) {
                $flags[] = SaleFlagReason::DeviceRetired->value;
            }

            $cashier = $attributes['cashier_membership_id'];

            if (! is_string($cashier) || ! Membership::query()->whereKey($cashier)->exists()) {
                $attributes['cashier_membership_id'] = null;
                $flags[] = SaleFlagReason::UnknownCashier->value;
            }
        }

        // CRD-03, ADR 0034 slice 4c: a payment taken on the till.
        if ($table === SyncTable::AccountPayments) {
            $attributes += [
                'store_id' => $device->store_id,
                'device_id' => $device->id,
                'occurred_at' => $item['at'],
            ];
        }

        if ($table->isMessageLog()) {
            $attributes += [
                'store_id' => $device->store_id,
                'device_id' => $device->id,
                'occurred_at' => $item['at'],
                'status' => MessageStatus::HandedOver->value,
            ];
        }

        if ($table === SyncTable::Sales && Sale::query()->where('receipt_number', $attributes['receipt_number'])->exists()) {
            $flags[] = SaleFlagReason::DuplicateReceiptNumber->value;
        }

        // POS-07, ADR 0031: customers are stored first in an upload, so one
        // still missing was refused or has not been sent yet.
        $customerId = $attributes['customer_id'] ?? null;

        if ($table === SyncTable::Sales && is_string($customerId) && ! Customer::query()->whereKey($customerId)->exists()) {
            $flags[] = SaleFlagReason::CustomerMissing->value;
        }

        try {
            DB::transaction(function () use ($model, $item, $attributes): void {
                $row = new $model;
                $row->forceFill(['id' => $item['id']] + $attributes)->save();
            });
        } catch (QueryException $e) {
            // An id taken by another business's row: row-level security hides
            // it from the check above, the primary key does not.
            if ($e->getCode() === '23505') {
                return UploadRefusal::DuplicateId;
            }

            throw $e;
        }

        return $flags;
    }

    /**
     * A till's adjustment or line, validated, never inserted as sent.
     *
     * @param  array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}  $item
     * @return array<string, mixed>|UploadRefusal
     */
    private function checkAdjustmentRow(array $item): array|UploadRefusal
    {
        $validator = Validator::make($item['data'], $item['table']->rules());

        if ($validator->fails()) {
            Log::info('sync.invalid_row', ['table' => $item['table']->value, 'id' => $item['id'], 'errors' => $validator->errors()->toArray()]);

            return UploadRefusal::Invalid;
        }

        $model = $item['table']->model();

        if ($model::query()->whereKey($item['id'])->exists()) {
            return UploadRefusal::DuplicateId;
        }

        /** @var array<string, mixed> */
        return $validator->validated();
    }

    /**
     * Writes each adjustment with its lines from this upload through
     * AdjustStock (ADR 0027 part 8). A line whose adjustment is not here is
     * refused: the till writes both in one transaction.
     *
     * @param  array<int, array{id: string, data: array<string, mixed>, at: CarbonImmutable}>  $adjustments
     * @param  array<int, array{id: string, data: array<string, mixed>}>  $lines
     * @return array<int, array{row_id: string|null, status: string, reason: string|null, flags: list<string>}|UploadRefusal>
     */
    private function adjust(Device $device, array $adjustments, array $lines): array
    {
        $outcomes = [];

        foreach ($adjustments as $index => $adjustment) {
            $mine = array_filter($lines, fn (array $line): bool => $line['data']['adjustment_id'] === $adjustment['id']);
            $data = $adjustment['data'];

            $flags = $this->adjustStock->fromTill(new TillAdjustmentData(
                id: $adjustment['id'],
                storeId: $device->store_id,
                deviceId: $device->id,
                membershipId: self::uuidOrNull($data['membership_id'] ?? null),
                approvedById: self::uuidOrNull($data['approved_by_membership_id'] ?? null),
                reason: AdjustmentReason::from(self::string($data['reason'])),
                note: is_string($data['note'] ?? null) ? $data['note'] : null,
                occurredAt: $adjustment['at'],
                lines: array_values(array_map(fn (array $line): TillAdjustmentLineData => new TillAdjustmentLineData(
                    id: $line['id'],
                    position: is_int($line['data']['position']) ? $line['data']['position'] : 0,
                    variantId: self::string($line['data']['variant_id']),
                    quantity: self::string($line['data']['quantity']),
                ), $mine)),
            ));

            if ($flags !== []) {
                Log::notice('sync.adjustment_flagged', ['adjustment_id' => $adjustment['id'], 'reasons' => $flags]);
            }

            $outcomes[$index] = ['row_id' => $adjustment['id'], 'status' => SyncUploadItem::APPLIED, 'reason' => null, 'flags' => $flags];

            foreach ($mine as $lineIndex => $line) {
                $outcomes[$lineIndex] = ['row_id' => $line['id'], 'status' => SyncUploadItem::APPLIED, 'reason' => null, 'flags' => []];
                unset($lines[$lineIndex]);
            }
        }

        foreach (array_keys($lines) as $lineIndex) {
            $outcomes[$lineIndex] = UploadRefusal::UnknownAdjustment;
        }

        return $outcomes;
    }

    /**
     * A till's count entry (ADR 0029 part 4b), validated, then written
     * through RunStockCount::fromTill with the device's shop and the item's
     * device time.
     *
     * @param  array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}  $item
     * @return array{row_id: string|null, status: string, reason: string|null, flags: list<string>}|UploadRefusal
     */
    private function countEntry(Device $device, array $item): array|UploadRefusal
    {
        $validator = Validator::make($item['data'], $item['table']->rules());

        if ($validator->fails()) {
            Log::info('sync.invalid_row', ['table' => $item['table']->value, 'id' => $item['id'], 'errors' => $validator->errors()->toArray()]);

            return UploadRefusal::Invalid;
        }

        $data = $validator->validated();
        $entry = $this->counts->fromTill(new TillCountEntryData(
            id: $item['id'],
            storeId: $device->store_id,
            deviceId: $device->id,
            countId: self::string($data['count_id']),
            variantId: self::string($data['variant_id']),
            round: is_int($data['round']) ? $data['round'] : 0,
            quantity: self::string($data['quantity']),
            membershipId: self::uuidOrNull($data['membership_id'] ?? null),
            occurredAt: $item['at'],
        ));

        if ($entry === null) {
            return UploadRefusal::UnknownCount;
        }

        if ($entry->flag !== null) {
            Log::notice('sync.count_entry_flagged', ['entry_id' => $entry->id, 'reason' => $entry->flag]);
        }

        return ['row_id' => $entry->id, 'status' => SyncUploadItem::APPLIED, 'reason' => null, 'flags' => $entry->flag === null ? [] : [$entry->flag]];
    }

    /**
     * An open ticket or one of its versions (ADR 0030), validated, then
     * written through RecordTicket with the device and the item's device
     * time. A save's cart is stored as the till sent it, once its money and
     * quantities pass the rules.
     *
     * @param  array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}  $item
     * @return list<string>|UploadRefusal
     */
    private function ticket(Device $device, array $item): array|UploadRefusal
    {
        $validator = Validator::make($item['data'], $item['table']->rules());

        if ($validator->fails()) {
            Log::info('sync.invalid_row', ['table' => $item['table']->value, 'id' => $item['id'], 'errors' => $validator->errors()->toArray()]);

            return UploadRefusal::Invalid;
        }

        $model = $item['table']->model();

        if ($model::query()->whereKey($item['id'])->exists()) {
            return UploadRefusal::DuplicateId;
        }

        $data = [];

        foreach ($validator->validated() as $field => $value) {
            $data[(string) $field] = $value;
        }

        try {
            return DB::transaction(fn (): array|UploadRefusal => $item['table'] === SyncTable::OpenTickets
                ? $this->tickets->ticket($device, $item['id'], $data, $item['at'])
                : $this->tickets->version($device, $item['id'], ['cart' => $item['data']['cart'] ?? null] + $data, $item['at']));
        } catch (QueryException $e) {
            // An id taken by another business's row (hidden by row-level security).
            if ($e->getCode() === '23505') {
                return UploadRefusal::DuplicateId;
            }

            throw $e;
        }
    }

    /**
     * A customer or consent from a till (ADR 0031), validated, then written
     * through RecordTillCustomer.
     *
     * @param  array{table: SyncTable, id: string, data: array<string, mixed>, at: CarbonImmutable}  $item
     * @return list<string>|UploadRefusal
     */
    private function customer(Device $device, array $item): array|UploadRefusal
    {
        $validator = Validator::make($item['data'], $item['table']->rules());

        if ($validator->fails()) {
            Log::info('sync.invalid_row', ['table' => $item['table']->value, 'id' => $item['id'], 'errors' => $validator->errors()->toArray()]);

            return UploadRefusal::Invalid;
        }

        $model = $item['table']->model();

        if ($model::query()->whereKey($item['id'])->exists()) {
            return UploadRefusal::DuplicateId;
        }

        $data = [];

        foreach ($validator->validated() as $field => $value) {
            $data[(string) $field] = $value;
        }

        try {
            return DB::transaction(fn (): array|UploadRefusal => $item['table'] === SyncTable::Customers
                ? $this->customers->customer($device, $item['id'], $data, $item['at'])
                : $this->customers->consent($device, $item['id'], $data, $item['at']));
        } catch (QueryException $e) {
            // An id taken by another business's row (hidden by row-level security).
            if ($e->getCode() === '23505') {
                return UploadRefusal::DuplicateId;
            }

            throw $e;
        }
    }

    /**
     * ADR 0034: checks a shift, cash event or count once it is stored.
     *
     * @return list<string>
     */
    private function shiftActivity(SyncTable $table, string $id): array
    {
        return match ($table) {
            SyncTable::Shifts => $this->shifts->afterShift(Shift::query()->findOrFail($id)),
            SyncTable::CashEvents => $this->shifts->afterCashEvent(CashEvent::query()->findOrFail($id)),
            default => $this->shifts->afterCount(ShiftCount::query()->findOrFail($id)),
        };
    }

    /**
     * POS-09: in block mode, a sale that took stock below zero is flagged,
     * after its movements are written.
     *
     * @return list<string>
     */
    private function flagNegativeStock(Sale $sale): array
    {
        $problems = $this->negativeStock->handle($sale);

        foreach ($problems as $reason => $details) {
            SaleFlag::query()->create(['sale_id' => $sale->id, 'reason' => $reason, 'details' => $details]);
        }

        return array_keys($problems);
    }

    /**
     * WAL-01 to WAL-02, ADR 0032, and CRD-01, ADR 0033: writes the sale's
     * wallet and account entries and flags what they found.
     *
     * @return list<string>
     */
    private function flagWallet(Sale $sale): array
    {
        // CRD-01, CRD-02, ADR 0033: and its account charges, with their flags.
        $problems = $this->wallet->forSale($sale) + $this->credit->forSale($sale);

        foreach ($problems as $reason => $details) {
            SaleFlag::query()->create(['sale_id' => $sale->id, 'reason' => $reason, 'details' => $details]);
        }

        return array_keys($problems);
    }

    private static function uuidOrNull(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? $value : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Recomputes a sale uploaded in this batch and stores one flag per
     * problem found.
     *
     * @param  list<string>  $writerFlags
     * @return list<string> Every flag reason for the sale.
     */
    private function flagSale(string $saleId, array $writerFlags, LicenceState $licence): array
    {
        $sale = Sale::query()->findOrFail($saleId);
        $problems = $this->checkSale->handle($sale);
        $this->auditApprovals->handle($sale);

        foreach ($writerFlags as $reason) {
            $problems[$reason] = ['receipt_number' => $sale->receipt_number];
        }

        if ($licence->suspendedSince !== null && $licence->suspendedAt(CarbonImmutable::instance($sale->device_created_at))) {
            $problems[SaleFlagReason::LicenceSuspended->value] = ['suspended_since' => $licence->suspendedSince->toIso8601String()];
        }

        foreach ($problems as $reason => $details) {
            SaleFlag::query()->create(['sale_id' => $saleId, 'reason' => $reason, 'details' => $details]);
        }

        if ($problems !== []) {
            Log::notice('sync.sale_flagged', ['sale_id' => $saleId, 'reasons' => array_keys($problems)]);
        }

        return array_keys($problems);
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array{row_id: string|null, status: string, reason: string, flags: list<string>}
     */
    private function refused(Device $device, array $envelope, UploadRefusal $reason): array
    {
        $id = $envelope['id'] ?? null;
        $rowId = is_string($id) && strlen($id) <= 64 ? $id : null;

        Log::warning('sync.client_defect', [
            'reason' => $reason->value,
            'device_id' => $device->id,
            'table' => is_string($envelope['table'] ?? null) ? $envelope['table'] : null,
            'id' => $rowId,
            'op' => is_string($envelope['op'] ?? null) ? $envelope['op'] : null,
        ]);

        return ['row_id' => $rowId, 'status' => SyncUploadItem::REFUSED, 'reason' => $reason->value, 'flags' => []];
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @param  array{row_id: string|null, status: string, reason: string|null, flags: list<string>}  $result
     */
    private function record(Device $device, ?string $key, array $envelope, array $result): void
    {
        $at = is_string($envelope['device_ts'] ?? null) ? $this->parseTime($envelope['device_ts']) : null;

        SyncUploadItem::query()->create([
            'device_id' => $device->id,
            'idempotency_key' => $key,
            'op' => is_string($envelope['op'] ?? null) ? Str::limit($envelope['op'], 8, '') : null,
            'table_name' => is_string($envelope['table'] ?? null) ? Str::limit($envelope['table'], 64, '') : null,
            'row_id' => $result['row_id'],
            'status' => $result['status'],
            'reason' => $result['reason'],
            'flags' => $result['flags'],
            'payload' => $envelope,
            'device_ts' => $at,
        ]);
    }

    /**
     * @param  list<mixed>  $items
     * @param  array<int, array{row_id: string|null, status: string, reason: string|null, flags: list<string>}>  $results
     */
    private function answer(array $items, array $results): UploadResult
    {
        $acked = [];
        $flagged = [];

        foreach ($items as $index => $raw) {
            $result = $results[$index] ?? null;

            if ($result === null) {
                continue; // A repeat of an earlier item in the same upload.
            }

            if ($result['status'] === SyncUploadItem::APPLIED && $result['row_id'] !== null) {
                $acked[] = $result['row_id'];
            }

            if ($result['reason'] !== null) {
                $flagged[] = ['id' => $result['row_id'], 'reason' => $result['reason']];
            }

            foreach ($result['flags'] as $flag) {
                $flagged[] = ['id' => $result['row_id'], 'reason' => $flag];
            }
        }

        return new UploadResult($acked, $flagged);
    }
}
