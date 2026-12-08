<?php

namespace App\Domain\Catalogue\Import;

use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Models\VariantPrice;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The products as a CSV with the import template's columns (spec 13.4,
 * ADR 0022, ADR 0024): one row per variant, its first pack in the pack
 * columns, and each further pack on a row of its own that repeats the
 * product, variant and SKU. Prices are the business-wide ones (not shop
 * prices), as decimal strings. Reads the current business.
 *
 * A file with a variant's second pack cannot be imported as it is: the
 * import takes one row per item and names the second row. Everything else
 * imports back unchanged.
 */
final readonly class ProductExport
{
    public function __construct(
        private ImportColumns $columns,
        private string $baseCurrency,
        private bool $withCosts,
    ) {}

    /**
     * The header and one line per variant and further pack.
     *
     * @param  Builder<Product>  $products
     * @return list<list<string>>
     */
    public function lines(Builder $products): array
    {
        $header = $this->columns->template();
        $lines = [$header];

        $products->with(['category', 'variants.prices', 'variants.barcodes', 'variants.packs.prices', 'variants.packs.barcodes'])
            ->chunk(200, function (Collection $chunk) use ($header, &$lines): void {
                foreach ($chunk as $product) {
                    foreach ($product->variants as $variant) {
                        $packs = $variant->packs->values();
                        $lines[] = self::ordered($header, [...$this->variantCells($product, $variant), ...$this->packCells($packs->first())]);

                        foreach ($packs->slice(1) as $pack) {
                            $lines[] = self::ordered($header, [...$this->identity($product, $variant), ...$this->packCells($pack)]);
                        }
                    }
                }
            });

        return $lines;
    }

    /**
     * What names the item: the product, the variant and its SKU.
     *
     * @return array<string, string>
     */
    private function identity(Product $product, ProductVariant $variant): array
    {
        return [
            ImportColumns::NAME => $product->name,
            ImportColumns::VARIANT => $variant->name ?? '',
            ImportColumns::SKU => $variant->sku,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function variantCells(Product $product, ProductVariant $variant): array
    {
        $cells = [
            ...$this->identity($product, $variant),
            ImportColumns::CATEGORY => $product->category->name ?? '',
            ImportColumns::BARCODES => implode(' ', $variant->barcodes->map(fn (VariantBarcode $barcode): string => $barcode->barcode)->all()),
            ImportColumns::UNIT => $variant->unit->value,
            ImportColumns::COST => $this->withCosts && $variant->cost_minor !== null
                ? (string) Money::ofMinor($variant->cost_minor, $this->baseCurrency)->getAmount()
                : '',
            ImportColumns::OPEN_PRICE => $variant->open_price ? 'yes' : 'no',
            ImportColumns::VAT => $product->tax_category->value,
        ];

        return [...$cells, ...$this->prices($variant->prices, '')];
    }

    /**
     * @return array<string, string>
     */
    private function packCells(?VariantPack $pack): array
    {
        if ($pack === null) {
            return [];
        }

        return [
            ImportColumns::PACK_NAME => $pack->name,
            ImportColumns::PACK_SIZE => (string) BigDecimal::of($pack->factor)->strippedOfTrailingZeros(),
            ImportColumns::PACK_BARCODE => (string) $pack->barcodes->first()?->barcode,
            ...$this->prices($pack->prices, 'Pack '),
        ];
    }

    /**
     * Prices by their column ("Retail USD", "Pack Retail USD").
     *
     * @param  Collection<int, VariantPrice>  $prices
     * @return array<string, string>
     */
    private function prices(Collection $prices, string $prefix): array
    {
        $cells = [];

        foreach ($this->columns->priceColumns() as $column) {
            $price = $prices->first(fn (VariantPrice $price): bool => $price->price_level_id === $column['level'] && $price->currency === $column['currency']);
            $cells[$prefix.$column['label']] = $price === null ? '' : (string) $price->price()->getAmount();
        }

        return $cells;
    }

    /**
     * The cells in the header's order, empty where the row has nothing.
     *
     * @param  list<string>  $header
     * @param  array<string, string>  $cells
     * @return list<string>
     */
    private static function ordered(array $header, array $cells): array
    {
        return array_map(fn (string $column): string => self::safe($cells[$column] ?? ''), $header);
    }

    /**
     * Text a spreadsheet would run as a formula gets a quote in front
     * (OWASP CSV injection).
     */
    private static function safe(string $cell): string
    {
        return $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell;
    }
}
