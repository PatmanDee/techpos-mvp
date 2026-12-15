<?php

namespace App\Domain\Expenses\Actions;

use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Expenses\ExpenseRates;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Shifts\CashEventKind;
use App\Domain\Shifts\CashEventReason;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Shifts\ShiftFlagReason;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Business;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * SHF-03, ADR 0035: the expense behind a till pay-out with the reason
 * "expense", made once. The pay-out already moved the cash, so this writes
 * no movement, and its audit entry names the category. Whatever the plan:
 * a till's expenses are always kept. Returns what to flag; nothing is
 * refused (ADR 0006).
 */
final readonly class RecordTillExpense
{
    public function __construct(private ExpenseRates $rates) {}

    public static function isExpense(CashEvent $event): bool
    {
        return $event->kind === CashEventKind::PayOut && $event->reason === CashEventReason::Expense;
    }

    /**
     * The category it counts under: "other" for none or one this server
     * does not know.
     */
    public static function category(CashEvent $event): ExpenseCategory
    {
        return ExpenseCategory::tryFrom((string) $event->expense_category) ?? ExpenseCategory::Other;
    }

    /**
     * @return list<ShiftFlagReason>
     */
    public function handle(CashEvent $event): array
    {
        if (! self::isExpense($event) || $event->currency === null || $event->amount_minor === null) {
            return [];
        }

        $flags = [];

        if (ExpenseCategory::tryFrom((string) $event->expense_category) === null) {
            $flags[] = ShiftFlagReason::ExpenseCategoryMissing;
        }

        $rate = $this->tillRate($event, $event->currency);

        if ($rate === null) {
            $flags[] = ShiftFlagReason::ExpenseRateMissing;
            $rate = $this->rates->at($event->store_id, $event->currency, CarbonImmutable::instance($event->device_created_at));
        }

        if ($rate !== null) {
            Expense::query()->firstOrCreate(
                ['cash_event_id' => $event->id],
                [
                    'store_id' => $event->store_id,
                    'category' => self::category($event),
                    'currency' => $event->currency,
                    'amount_minor' => $event->amount_minor,
                    'rate' => $rate,
                    'method' => 'cash',
                    'spent_on' => $event->device_created_at->copy()->setTimezone(TaxRates::TIMEZONE)->format('Y-m-d'),
                    'note' => $event->note,
                    'membership_id' => $event->membership_id,
                ],
            );
        }

        return $flags;
    }

    /**
     * The rate the till used, when it can be one: above zero, and 1 for the
     * base currency.
     */
    private function tillRate(CashEvent $event, string $currency): ?string
    {
        if ($event->rate === null) {
            return null;
        }

        $rate = BigDecimal::of($event->rate);
        $isBase = $currency === Business::query()->findOrFail($event->business_id)->base_currency;

        return ! $rate->isPositive() || ($isBase && ! $rate->isEqualTo(1)) ? null : $event->rate;
    }
}
