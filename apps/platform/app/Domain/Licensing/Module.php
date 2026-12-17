<?php

namespace App\Domain\Licensing;

/**
 * What a business may use (ADR 0016). Core is always on; plans bundle the
 * others; Fiscal and Messaging are add-ons. Each module is a Pennant
 * feature scoped to the business.
 */
enum Module: string
{
    /** Settings, shops, staff and devices. */
    case Core = 'core';

    /** The till: sales, tenders, refunds (POS). */
    case Selling = 'selling';

    /** Stock: counts, receiving, adjustments. */
    case Inventory = 'inventory';

    /** Expenses in the office and the profit page (EXP-01, EXP-03, ADR 0035). */
    case Insights = 'insights';

    /** Checking electronic payments against the provider (PAY-11, ADR 0036). */
    case Payments = 'payments';

    /** ZIMRA fiscalisation (spec 13). */
    case Fiscal = 'fiscal';

    /** WhatsApp and SMS bundles (Stage 8). */
    case Messaging = 'messaging';

    public function isAddOn(): bool
    {
        return $this === self::Fiscal || $this === self::Messaging;
    }

    /**
     * The Pennant feature name.
     */
    public function feature(): string
    {
        return 'module.'.$this->value;
    }

    public function label(): string
    {
        $label = trans('admin.modules.'.$this->value);

        return is_string($label) ? $label : $this->value;
    }

    /**
     * @return list<self>
     */
    public static function addOns(): array
    {
        return array_values(array_filter(self::cases(), fn (self $module): bool => $module->isAddOn()));
    }

    /**
     * Known modules from stored keys, in the order of this enum, without
     * duplicates. Unknown keys are dropped.
     *
     * @param  iterable<mixed>  $keys
     * @return list<self>
     */
    public static function fromKeys(iterable $keys): array
    {
        $wanted = [];

        foreach ($keys as $key) {
            if (is_string($key) && self::tryFrom($key) !== null) {
                $wanted[$key] = true;
            }
        }

        return array_values(array_filter(self::cases(), fn (self $module): bool => isset($wanted[$module->value])));
    }

    /**
     * @param  list<self>  $modules
     * @return list<string>
     */
    public static function keys(array $modules): array
    {
        return array_map(fn (self $module): string => $module->value, $modules);
    }
}
