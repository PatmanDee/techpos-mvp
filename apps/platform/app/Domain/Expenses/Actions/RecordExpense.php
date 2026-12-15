<?php

namespace App\Domain\Expenses\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Expenses\Data\NewExpense;
use App\Domain\Expenses\ExpenseRates;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Photos\ReceiptPhotos;
use App\Domain\Expenses\PossibleDuplicates;
use App\Domain\Tenancy\TenantContext;
use App\Support\Translation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * EXP-01, ADR 0035: an expense paid outside the till, recorded in the
 * office in any currency the business uses, at the rate of the day it was
 * paid, stored once. Moves no till cash. Audited with the currency, amount
 * and category, never the note. Returns null when the key was already used.
 */
final readonly class RecordExpense
{
    public function __construct(
        private ExpenseRates $rates,
        private PossibleDuplicates $duplicates,
        private ReceiptPhotos $photos,
        private TenantContext $tenant,
        private Audit $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(NewExpense $new, ?string $membershipId): ?Expense
    {
        if (Expense::query()->whereKey($new->key)->exists()) {
            return null;
        }

        $currency = $new->amount->getCurrency()->getCurrencyCode();
        $rate = $this->rates->on($new->storeId, $currency, $new->spentOn)
            ?? throw ValidationException::withMessages(['currency' => Translation::line('backoffice.expenses.errors.no_rate', ['currency' => $currency])]);

        if (! $new->confirmed) {
            $this->duplicates->warn($new->storeId, $new->amount, $new->spentOn);
        }

        $path = $new->photo === null ? null : $this->photos->store($this->tenant->requireBusinessId(), $new->key, $new->photo);

        try {
            return DB::transaction(function () use ($new, $currency, $rate, $path, $membershipId): Expense {
                $expense = new Expense([
                    'store_id' => $new->storeId,
                    'category' => $new->category,
                    'currency' => $currency,
                    'amount_minor' => $new->amount->getMinorAmount()->toInt(),
                    'rate' => $rate,
                    'method' => $new->method,
                    'payment_method_id' => $new->paymentMethodId,
                    'spent_on' => $new->spentOn->format('Y-m-d'),
                    'note' => $new->note,
                    'photo_path' => $path,
                    'membership_id' => $membershipId,
                ]);
                $expense->id = $new->key;
                $expense->save();

                $this->audit->record('expense.recorded', $expense, after: [
                    'currency' => $currency, 'amount_minor' => $expense->amount_minor, 'category' => $new->category->value,
                ]);

                return $expense;
            });
        } catch (UniqueConstraintViolationException) {
            // The same submit won the race; its photo is at the same path.
            return null;
        } catch (Throwable $e) {
            if ($path !== null) {
                $this->photos->delete($path);
            }

            throw $e;
        }
    }
}
