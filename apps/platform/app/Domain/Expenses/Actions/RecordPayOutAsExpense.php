<?php

namespace App\Domain\Expenses\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Expenses\ExpenseRates;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\PossibleDuplicates;
use App\Domain\Shifts\CashEventKind;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Tax\TaxRates;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SHF-03, ADR 0035: "Record as expense" on a till pay-out made before
 * expenses existed, or one the server could not make an expense from. Once
 * per pay-out; the cash already moved. Owner withdrawals, bank deposits,
 * drops and stock bought are never expenses.
 */
final readonly class RecordPayOutAsExpense
{
    public function __construct(private ExpenseRates $rates, private PossibleDuplicates $duplicates, private Audit $audit) {}

    /**
     * @throws ValidationException
     */
    public function handle(CashEvent $event, ExpenseCategory $category, ?string $membershipId, bool $confirmed): Expense
    {
        if ($event->kind !== CashEventKind::PayOut || $event->reason?->mayBeExpense() !== true || $event->currency === null || $event->amount_minor === null) {
            throw ValidationException::withMessages(['category' => Translation::line('backoffice.expenses.errors.not_an_expense')]);
        }

        $existing = Expense::query()->where('cash_event_id', $event->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $at = CarbonImmutable::instance($event->device_created_at)->setTimezone(TaxRates::TIMEZONE);
        $rate = $this->rates->at($event->store_id, $event->currency, $at)
            ?? throw ValidationException::withMessages(['category' => Translation::line('backoffice.expenses.errors.no_rate', ['currency' => $event->currency])]);

        if (! $confirmed) {
            $this->duplicates->warn($event->store_id, Money::ofMinor($event->amount_minor, $event->currency), $at);
        }

        return DB::transaction(function () use ($event, $category, $membershipId, $rate, $at): Expense {
            $expense = Expense::query()->firstOrCreate(
                ['cash_event_id' => $event->id],
                [
                    'store_id' => $event->store_id,
                    'category' => $category,
                    'currency' => $event->currency,
                    'amount_minor' => $event->amount_minor,
                    'rate' => $rate,
                    'method' => 'cash',
                    'spent_on' => $at->format('Y-m-d'),
                    'note' => $event->note,
                    'membership_id' => $membershipId,
                ],
            );

            if ($expense->wasRecentlyCreated) {
                $this->audit->record('expense.recorded', $expense, after: [
                    'currency' => $event->currency, 'amount_minor' => $event->amount_minor, 'category' => $category->value,
                ]);
            }

            return $expense;
        });
    }
}
