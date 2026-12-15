<?php

namespace App\Domain\Expenses;

use App\Domain\Expenses\Models\Expense;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0035: the same amount for the same shop within a day either side is
 * probably one expense recorded twice, most often once at the till and
 * once in the office. A warning only: the person can save it anyway.
 */
final class PossibleDuplicates
{
    public function find(?string $storeId, Money $amount, CarbonImmutable $day): ?Expense
    {
        return Expense::query()
            ->whereNull('reverses_id')
            ->where('currency', $amount->getCurrency()->getCurrencyCode())
            ->where('amount_minor', $amount->getMinorAmount()->toInt())
            ->whereBetween('spent_on', [$day->subDay()->format('Y-m-d'), $day->addDay()->format('Y-m-d')])
            ->when($storeId !== null, fn (Builder $q) => $q->where(fn (Builder $shop) => $shop->where('store_id', $storeId)->orWhereNull('store_id')))
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('expenses as r')->whereColumn('r.reverses_id', 'expenses.id'))
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @throws ValidationException on the field "duplicate"
     */
    public function warn(?string $storeId, Money $amount, CarbonImmutable $day): void
    {
        $found = $this->find($storeId, $amount, $day);

        if ($found !== null) {
            throw ValidationException::withMessages(['duplicate' => Translation::line('backoffice.expenses.errors.duplicate', [
                'amount' => $found->currency.' '.$found->money()->getAmount(),
                'category' => mb_strtolower($found->category->label()),
                'day' => $found->spent_on->format('j M Y'),
            ])]);
        }
    }
}
