<?php

namespace App\Domain\Licensing;

/**
 * Spec 13, ADR 0016: a VAT-registered business that sells through ZimOrbit
 * must fiscalise, so its licence must include Fiscal. Checked when an
 * operator changes a licence and when an owner turns VAT registration on.
 */
final class FiscalRule
{
    /**
     * @param  list<Module>  $modules
     */
    public static function isMet(bool $vatRegistered, array $modules): bool
    {
        return ! $vatRegistered
            || ! in_array(Module::Selling, $modules, true)
            || in_array(Module::Fiscal, $modules, true);
    }
}
