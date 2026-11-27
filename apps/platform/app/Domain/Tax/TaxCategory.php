<?php

namespace App\Domain\Tax;

/**
 * VAT categories (TAX-02). Zero-rated and exempt both carry 0%, but stay
 * apart because VAT returns and FDMS tell them apart.
 */
enum TaxCategory: string
{
    case Standard = 'standard';
    case ZeroRated = 'zero_rated';
    case Exempt = 'exempt';

    public function label(): string
    {
        $label = trans('backoffice.tax_categories.'.$this->value);

        return is_string($label) ? $label : $this->value;
    }
}
