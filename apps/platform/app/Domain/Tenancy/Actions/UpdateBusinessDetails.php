<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\FiscalRule;
use App\Domain\Tenancy\Data\BusinessDetails;
use App\Domain\Tenancy\Models\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * ONB-02: changes the business details after onboarding. The base currency
 * is not among them: every stored sale and rate refers to it (ADR 0014).
 * Audits the fields that changed, and nothing when none did. A business
 * that sells may turn VAT registration on only once its licence includes
 * Fiscal (spec 13, ADR 0016); only ZimOrbit can add it.
 */
final readonly class UpdateBusinessDetails
{
    public function __construct(
        private Audit $audit,
        private Entitlements $entitlements,
    ) {}

    public function handle(Business $business, BusinessDetails $details): Business
    {
        if ($details->vatRegistered && ($details->tin === null || $details->vatNumber === null)) {
            throw new InvalidArgumentException('A VAT-registered business needs a TIN and a VAT number.');
        }

        if ($details->vatRegistered && ! $business->vat_registered
            && ! FiscalRule::isMet(true, $this->entitlements->modules($business->id))) {
            throw ValidationException::withMessages([
                'vat_registered' => __('A VAT-registered business that sells must fiscalise. Ask ZimOrbit to add Fiscal to your plan first.'),
            ]);
        }

        $after = $details->toColumns();
        $before = [];

        foreach ($after as $column => $value) {
            $current = $business->getAttribute($column);
            $before[$column] = $current instanceof \BackedEnum ? $current->value : $current;
        }

        $changed = array_keys(array_diff_assoc(
            array_map(self::comparable(...), $after),
            array_map(self::comparable(...), $before),
        ));

        if ($changed === []) {
            return $business;
        }

        return DB::transaction(function () use ($business, $after, $before, $changed): Business {
            $business->forceFill($after)->save();

            $this->audit->record(
                'business.updated',
                $business,
                before: array_intersect_key($before, array_flip($changed)),
                after: array_intersect_key($after, array_flip($changed)),
            );

            return $business;
        });
    }

    private static function comparable(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
