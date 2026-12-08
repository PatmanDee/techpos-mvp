<?php

namespace App\Domain\Catalogue\Import;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Unit;
use App\Domain\Tax\TaxCategory;
use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * One row of a product import (MIG-03, ADR 0022), read from its cells with
 * the product form's rules: amounts are decimal strings with a point,
 * never floats; barcodes need a scanner-readable check digit; a SKU is up
 * to 32 letters, digits, dots, dashes or underscores. Empty cells are null:
 * on an existing item they change nothing. The first problem found is the
 * row's error.
 */
final readonly class ImportRow
{
    public const array YES = ['yes', 'y', 'true', '1'];

    public const array NO = ['no', 'n', 'false', '0'];

    /**
     * @param  list<string>  $cells
     * @param  list<string>  $barcodes
     * @param  array<string, array<string, Money>>  $prices
     * @param  array<string, array<string, Money>>  $packPrices
     * @param  array{column: string, message: string}|null  $error
     */
    public function __construct(
        public int $line,
        public array $cells,
        public ?string $name,
        public ?string $variant,
        public ?string $category,
        public ?string $sku,
        public array $barcodes,
        public ?Unit $unit,
        public ?Money $cost,
        public bool $costTyped,
        public ?bool $openPrice,
        public ?TaxCategory $taxCategory,
        public array $prices,
        public ?string $packName,
        public ?string $packSize,
        public ?string $packBarcode,
        public array $packPrices,
        public ?array $error,
    ) {}

    /**
     * @param  array{line: int, cells: list<string>}  $row
     */
    public static function read(array $row, ColumnMap $map, string $baseCurrency): self
    {
        $cells = $row['cells'];
        $errors = [];
        $text = fn (string $column): ?string => ($value = $map->cell($cells, $column)) === '' ? null : $value;

        $name = $text(ImportColumns::NAME);
        $variant = $text(ImportColumns::VARIANT);
        $category = $text(ImportColumns::CATEGORY);
        $sku = $text(ImportColumns::SKU);
        $packName = $text(ImportColumns::PACK_NAME);
        $packSize = $text(ImportColumns::PACK_SIZE);
        $packBarcode = $text(ImportColumns::PACK_BARCODE);

        if ($name !== null && mb_strlen($name) > 255) {
            $errors[] = [ImportColumns::NAME, __('A name is up to 255 characters.')];
        }

        if ($variant !== null && mb_strlen($variant) > 64) {
            $errors[] = [ImportColumns::VARIANT, __('A variant name is up to 64 characters.')];
        }

        if ($category !== null && mb_strlen($category) > 255) {
            $errors[] = [ImportColumns::CATEGORY, __('A category name is up to 255 characters.')];
        }

        if ($sku !== null && preg_match('/^[A-Za-z0-9._\-]{1,32}$/D', $sku) !== 1) {
            $errors[] = [ImportColumns::SKU, __('A SKU is up to 32 letters, digits, dots, dashes or underscores.')];
        }

        $barcodes = [];

        foreach (preg_split('/[\s|;,]+/', $map->cell($cells, ImportColumns::BARCODES), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $barcode) {
            if (! Barcode::isValid($barcode)) {
                $errors[] = [ImportColumns::BARCODES, __('This is not a barcode a scanner can read. Check the digits.')];
            } elseif (in_array($barcode, $barcodes, true)) {
                $errors[] = [ImportColumns::BARCODES, __('This barcode is listed twice.')];
            }

            $barcodes[] = $barcode;
        }

        if (count($barcodes) > 10) {
            $errors[] = [ImportColumns::BARCODES, __('A variant has up to 10 barcodes.')];
        }

        $unitText = $text(ImportColumns::UNIT);
        $unit = $unitText === null ? null : Unit::tryFrom(mb_strtolower($unitText));

        if ($unitText !== null && $unit === null) {
            $errors[] = [ImportColumns::UNIT, __('Use one of the units: each, kg, g, l, ml, m.')];
        }

        $costText = $text(ImportColumns::COST);
        $cost = null;

        if ($costText !== null) {
            if (self::isAmount($costText, $baseCurrency)) {
                $cost = Money::of($costText, $baseCurrency);
            } else {
                $errors[] = [ImportColumns::COST, __('Enter the cost as an amount with a point, for example 1.50.')];
            }
        }

        $openText = $text(ImportColumns::OPEN_PRICE);
        $openPrice = null;

        if ($openText !== null) {
            $lower = mb_strtolower($openText);
            $openPrice = in_array($lower, self::YES, true) ? true : (in_array($lower, self::NO, true) ? false : null);

            if ($openPrice === null) {
                $errors[] = [ImportColumns::OPEN_PRICE, __('Write yes or no.')];
            }
        }

        $vatText = $text(ImportColumns::VAT);
        $taxCategory = null;

        if ($vatText !== null) {
            $taxCategory = TaxCategory::tryFrom(str_replace([' ', '-'], '_', mb_strtolower($vatText)));

            if ($taxCategory === null) {
                $errors[] = [ImportColumns::VAT, __('Use standard, zero_rated or exempt.')];
            }
        }

        if ($packBarcode !== null && ! Barcode::isValid($packBarcode)) {
            $errors[] = [ImportColumns::PACK_BARCODE, __('This is not a barcode a scanner can read. Check the digits.')];
        } elseif ($packBarcode !== null && in_array($packBarcode, $barcodes, true)) {
            $errors[] = [ImportColumns::PACK_BARCODE, __('This barcode is listed twice.')];
        }

        if ($packName !== null && mb_strlen($packName) > 32) {
            $errors[] = [ImportColumns::PACK_NAME, __('A pack name is up to 32 characters.')];
        }

        [$prices, $priceErrors] = self::prices($map->prices, $cells);
        [$packPrices, $packPriceErrors] = self::prices($map->packPrices, $cells);
        array_push($errors, ...$priceErrors, ...$packPriceErrors);

        if (($packSize !== null || $packBarcode !== null || $packPrices !== []) && $packName === null) {
            $errors[] = [ImportColumns::PACK_NAME, __('Give the pack a name, for example Case.')];
        }

        $first = $errors[0] ?? null;

        return new self(
            line: $row['line'],
            cells: $cells,
            name: $name,
            variant: $variant,
            category: $category,
            sku: $sku,
            barcodes: $barcodes,
            unit: $unit,
            cost: $cost,
            costTyped: $costText !== null,
            openPrice: $openPrice,
            taxCategory: $taxCategory,
            prices: $prices,
            packName: $packName,
            packSize: $packSize,
            packBarcode: $packBarcode,
            packPrices: $packPrices,
            error: $first === null ? null : ['column' => $first[0], 'message' => $first[1]],
        );
    }

    /**
     * The same row with an error found later (a duplicate, a rule of the
     * product as a whole), unless it already has one.
     */
    public function withError(string $column, string $message): self
    {
        if ($this->error !== null) {
            return $this;
        }

        return new self(
            $this->line, $this->cells, $this->name, $this->variant, $this->category, $this->sku, $this->barcodes,
            $this->unit, $this->cost, $this->costTyped, $this->openPrice, $this->taxCategory, $this->prices,
            $this->packName, $this->packSize, $this->packBarcode, $this->packPrices,
            ['column' => $column, 'message' => $message],
        );
    }

    /**
     * Whole units and up to the currency's decimals, with a point.
     */
    public static function isAmount(string $amount, string $currency): bool
    {
        $digits = Currency::of($currency)->getDefaultFractionDigits();
        $pattern = $digits === 0 ? '/^\d{1,9}$/D' : '/^\d{1,9}(\.\d{1,'.$digits.'})?$/D';

        return preg_match($pattern, $amount) === 1;
    }

    /**
     * @param  list<array{index: int, column: string, level: string, currency: string}>  $columns
     * @param  list<string>  $cells
     * @return array{0: array<string, array<string, Money>>, 1: list<array{0: string, 1: string}>}
     */
    private static function prices(array $columns, array $cells): array
    {
        $prices = [];
        $errors = [];

        foreach ($columns as $column) {
            $amount = $cells[$column['index']] ?? '';

            if ($amount === '') {
                continue;
            }

            if (self::isAmount($amount, $column['currency'])) {
                $prices[$column['level']][$column['currency']] = Money::of($amount, $column['currency']);
            } else {
                $errors[] = [$column['column'], __('Enter the price as an amount with a point, for example 2.50.')];
            }
        }

        return [$prices, $errors];
    }
}
