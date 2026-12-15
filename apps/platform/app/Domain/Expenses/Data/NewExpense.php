<?php

namespace App\Domain\Expenses\Data;

use App\Domain\Expenses\ExpenseCategory;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An expense typed in the office (EXP-01, ADR 0035). The key is its id, so
 * a repeated submit writes once. A null shop is the whole business. The
 * photo is the uploaded file's bytes. `confirmed` is true once the person
 * has seen that it looks like one already recorded.
 */
final readonly class NewExpense
{
    public function __construct(
        public string $key,
        public ?string $storeId,
        public ExpenseCategory $category,
        public Money $amount,
        public string $method,
        public ?string $paymentMethodId,
        public CarbonImmutable $spentOn,
        public ?string $note = null,
        public ?string $photo = null,
        public bool $confirmed = false,
    ) {}
}
