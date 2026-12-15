<?php

namespace App\Domain\Expenses\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Expenses\Models\Expense;
use App\Support\Translation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0035, ADR 0004: undoes an expense with a row of the opposite amount,
 * at the same rate and on the same day, so that day's profit is right
 * again. Once per expense, whoever asks first. Never moves till cash: money
 * put back in a drawer is a pay-in on the till.
 */
final readonly class ReverseExpense
{
    public function __construct(private Audit $audit) {}

    /**
     * @throws ValidationException
     */
    public function handle(Expense $expense, string $reason, ?string $membershipId): Expense
    {
        if ($expense->reverses_id !== null) {
            throw ValidationException::withMessages(['reason' => Translation::line('backoffice.expenses.errors.is_reversal')]);
        }

        return DB::transaction(function () use ($expense, $reason, $membershipId): Expense {
            $reversal = Expense::query()->firstOrCreate(
                ['reverses_id' => $expense->id],
                [
                    'store_id' => $expense->store_id,
                    'category' => $expense->category,
                    'currency' => $expense->currency,
                    'amount_minor' => $expense->money()->negated()->getMinorAmount()->toInt(),
                    'rate' => $expense->rate,
                    'method' => $expense->method,
                    'payment_method_id' => $expense->payment_method_id,
                    'spent_on' => $expense->spent_on->format('Y-m-d'),
                    'note' => $reason,
                    'membership_id' => $membershipId,
                ],
            );

            if ($reversal->wasRecentlyCreated) {
                $this->audit->record('expense.reversed', $expense, after: [
                    'currency' => $expense->currency, 'amount_minor' => $expense->amount_minor, 'category' => $expense->category->value,
                ]);
            }

            return $reversal;
        });
    }
}
