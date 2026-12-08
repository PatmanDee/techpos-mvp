<?php

namespace App\Domain\Catalogue\Import;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Tenancy\Models\Business;

/**
 * The columns of the product import (MIG-03, ADR 0022), for the current
 * business: fixed columns, one "<level> <currency>" column per active price
 * level and priced-in currency, and the pack columns. Headers are matched
 * whatever the case and spacing; they stay in English, like the template.
 */
final readonly class ImportColumns
{
    public const string NAME = 'Name';

    public const string VARIANT = 'Variant';

    public const string CATEGORY = 'Category';

    public const string SKU = 'SKU';

    public const string BARCODES = 'Barcodes';

    public const string UNIT = 'Unit';

    public const string COST = 'Cost';

    public const string OPEN_PRICE = 'Price at till';

    public const string VAT = 'VAT';

    public const string PACK_NAME = 'Pack name';

    public const string PACK_SIZE = 'Pack size';

    public const string PACK_BARCODE = 'Pack barcode';

    private const array FIXED = [self::NAME, self::VARIANT, self::CATEGORY, self::SKU, self::BARCODES, self::UNIT, self::COST, self::OPEN_PRICE, self::VAT, self::PACK_NAME, self::PACK_SIZE, self::PACK_BARCODE];

    /**
     * @param  list<array{id: string, name: string}>  $levels
     * @param  list<string>  $currencies
     */
    private function __construct(
        private array $levels,
        private array $currencies,
        private bool $vatRegistered,
    ) {}

    public static function for(Business $business): self
    {
        $levels = [];

        foreach (PriceLevel::query()->whereNull('archived_at')->orderBy('position')->get() as $level) {
            $levels[] = ['id' => $level->id, 'name' => $level->name];
        }

        return new self($levels, PricedCurrencies::of($business), $business->vat_registered);
    }

    /**
     * The template's header row.
     *
     * @return list<string>
     */
    public function template(): array
    {
        $header = [self::NAME, self::VARIANT, self::CATEGORY, self::SKU, self::BARCODES, self::UNIT, self::COST, self::OPEN_PRICE];

        if ($this->vatRegistered) {
            $header[] = self::VAT;
        }

        foreach ($this->priceColumns() as $column) {
            $header[] = $column['label'];
        }

        array_push($header, self::PACK_NAME, self::PACK_SIZE, self::PACK_BARCODE);

        foreach ($this->priceColumns() as $column) {
            $header[] = 'Pack '.$column['label'];
        }

        return $header;
    }

    /**
     * Maps a file's header to columns. Every header must be a known column,
     * once; Name is required.
     *
     * @param  list<string>  $header
     */
    public function map(array $header): ColumnMap
    {
        $known = [];

        foreach (self::FIXED as $fixed) {
            $known[self::key($fixed)] = ['kind' => 'fixed', 'column' => $fixed];
        }

        foreach ($this->priceColumns() as $column) {
            $known[self::key($column['label'])] = ['kind' => 'price', 'column' => $column['label'], 'level' => $column['level'], 'currency' => $column['currency']];
            $known[self::key('Pack '.$column['label'])] = ['kind' => 'pack_price', 'column' => 'Pack '.$column['label'], 'level' => $column['level'], 'currency' => $column['currency']];
        }

        $fixed = [];
        $prices = [];
        $packPrices = [];
        $seen = [];
        $errors = [];

        foreach ($header as $index => $label) {
            $key = self::key($label);

            if ($key === '') {
                continue;
            }

            $column = $known[$key] ?? null;

            if ($column === null) {
                $errors[] = __('Column ":column" is not one of the template\'s columns.', ['column' => $label]);

                continue;
            }

            if (isset($seen[$key])) {
                $errors[] = __('Column ":column" appears twice.', ['column' => $label]);

                continue;
            }

            $seen[$key] = true;

            if ($column['kind'] === 'fixed') {
                $fixed[$column['column']] = $index;
            } elseif ($column['kind'] === 'price') {
                $prices[] = ['index' => $index, 'column' => $column['column'], 'level' => $column['level'], 'currency' => $column['currency']];
            } else {
                $packPrices[] = ['index' => $index, 'column' => $column['column'], 'level' => $column['level'], 'currency' => $column['currency']];
            }
        }

        if (! isset($fixed[self::NAME])) {
            array_unshift($errors, __('The file needs a Name column. Start from the template.'));
        }

        return new ColumnMap($fixed, $prices, $packPrices, $errors);
    }

    /**
     * The header of the Retail price in a currency, for messages.
     */
    public function retailLabel(string $currency): string
    {
        foreach ($this->priceColumns() as $column) {
            if ($column['currency'] === $currency) {
                return $column['label'];
            }
        }

        return 'Retail '.$currency;
    }

    /**
     * One column per active price level and priced-in currency, in the
     * template's order ("Retail USD"; packs add "Pack " in front).
     *
     * @return list<array{label: string, level: string, currency: string}>
     */
    public function priceColumns(): array
    {
        $columns = [];

        foreach ($this->levels as $level) {
            foreach ($this->currencies as $currency) {
                $columns[] = ['label' => $level['name'].' '.$currency, 'level' => $level['id'], 'currency' => $currency];
            }
        }

        return $columns;
    }

    private static function key(string $label): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($label)));
    }
}
