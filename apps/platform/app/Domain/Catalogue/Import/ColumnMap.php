<?php

namespace App\Domain\Catalogue\Import;

/**
 * Where each column of an uploaded file is (ADR 0022), or why the header
 * cannot be read.
 */
final readonly class ColumnMap
{
    /**
     * @param  array<string, int>  $fixed  Fixed column name to cell index.
     * @param  list<array{index: int, column: string, level: string, currency: string}>  $prices
     * @param  list<array{index: int, column: string, level: string, currency: string}>  $packPrices
     * @param  list<string>  $errors
     */
    public function __construct(
        public array $fixed,
        public array $prices,
        public array $packPrices,
        public array $errors,
    ) {}

    /**
     * A fixed column's cell, or '' when the file has no such column.
     *
     * @param  list<string>  $cells
     */
    public function cell(array $cells, string $column): string
    {
        $index = $this->fixed[$column] ?? null;

        return $index === null ? '' : ($cells[$index] ?? '');
    }
}
