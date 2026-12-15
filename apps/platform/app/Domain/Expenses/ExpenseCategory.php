<?php

namespace App\Domain\Expenses;

use App\Support\Translation;

/**
 * What an expense was for (EXP-01, ADR 0035): the spec's fixed list.
 * Buying stock is not an expense: it counts as cost of goods once sold.
 */
enum ExpenseCategory: string
{
    case Rent = 'rent';
    case Electricity = 'electricity';
    case Transport = 'transport';
    case Wages = 'wages';
    case Airtime = 'airtime';
    /** Costs around stock, such as packaging or delivery; never the stock itself. */
    case StockRelated = 'stock_related';
    case Other = 'other';

    public function label(): string
    {
        return Translation::line('backoffice.expenses.categories.'.$this->value);
    }
}
