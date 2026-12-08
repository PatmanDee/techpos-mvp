<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Data\PackData;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Data\VariantData;
use App\Domain\Catalogue\Import\CsvFile;
use App\Domain\Catalogue\Import\ImportColumns;
use App\Domain\Catalogue\Import\ImportResult;
use App\Domain\Catalogue\Import\ImportRow;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Catalogue\Unit;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * MIG-03, PRD-10, ADR 0022: products from a CSV file, checked (a preview)
 * or saved.
 *
 * - A row whose SKU, else one of its barcodes, the business already has
 *   updates that item: only its filled cells change. Other rows create
 *   products; rows with the same name are one product, each with its own
 *   variant name.
 * - Every product is saved by SaveProduct, so the form's rules hold (SKU
 *   and barcode uniqueness, automatic SKUs, price history), each in its own
 *   savepoint: a bad product never stops the good ones.
 * - A preview does all of it in a transaction that is rolled back, so it
 *   reports exactly what saving would do. Saving checks everything again.
 * - One `product.imported` audit entry, none when nothing was saved.
 */
final readonly class ImportProducts
{
    public const int MAX_ROWS = 500;

    public function __construct(
        private TenantContext $tenant,
        private Audit $audit,
        private SaveProduct $save,
    ) {}

    public function run(ProductImport $import, string $contents, bool $commit, bool $mayChangeCosts): ImportResult
    {
        $csv = CsvFile::read($contents);
        $business = Business::query()->whereKey($this->tenant->requireBusinessId())->firstOrFail();
        $columns = ImportColumns::for($business);
        $map = $columns->map($csv->header);

        if ($map->errors !== []) {
            return ImportResult::fileErrors($map->errors, $csv->header);
        }

        if ($csv->rows === []) {
            return ImportResult::fileErrors([__('The file has no rows under its header.')], $csv->header);
        }

        if (count($csv->rows) > self::MAX_ROWS) {
            return ImportResult::fileErrors([__('A file holds up to :count rows. Split it into smaller files.', ['count' => number_format(self::MAX_ROWS)])], $csv->header);
        }

        $rows = array_map(fn (array $row): ImportRow => ImportRow::read($row, $map, $business->base_currency), $csv->rows);

        DB::beginTransaction();

        try {
            $result = $this->importRows($rows, $csv->header, $business, $columns, $mayChangeCosts);

            if ($commit && $result->savedAnything()) {
                $counts = $result->counts();
                $this->audit->record('product.imported', $import, after: [
                    'file' => $import->file_name,
                    'rows' => $counts['rows'],
                    'created' => $counts['created'],
                    'updated' => $counts['updated'],
                    'unchanged' => $counts['unchanged'],
                    'errors' => $counts['errors'],
                    'categories_created' => $counts['categories_created'],
                ]);
            }

            $commit ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $result;
    }

    /**
     * @param  list<ImportRow>  $rows
     * @param  list<string>  $header
     */
    private function importRows(array $rows, array $header, Business $business, ImportColumns $columns, bool $mayChangeCosts): ImportResult
    {
        // The same lock as the product form: SKU numbering and uniqueness checks never interleave.
        Business::query()->whereKey($business->id)->lockForUpdate()->first();

        $retailLabel = $columns->retailLabel($business->base_currency);
        [$rows, $matches] = $this->match($rows);
        $rows = $this->checkDuplicates($rows, $matches);
        $retail = PriceLevel::query()->where('key', PriceLevel::RETAIL)->first();
        $retailId = $retail === null ? '' : $retail->id;
        $groups = $this->group($rows, $matches, $retailLabel, $retailId, $business->base_currency);

        $outcomes = [];
        $categoriesCreated = 0;
        $costsIgnored = false;

        foreach ($rows as $row) {
            $costsIgnored = $costsIgnored || (! $mayChangeCosts && $row->costTyped);
        }

        foreach ($groups['rows'] as $row) {
            if ($row->error !== null) {
                $outcomes[$row->line] = $this->outcome($row, 'error', $row->name ?? $this->productName($matches[$row->line] ?? null));
            }
        }

        foreach ($groups['products'] as $group) {
            /** @var list<ImportRow> $members */
            $members = $group['rows'];
            $product = $group['product'];

            $lines = [];

            // A plain savepoint per product, so a bad one never stops the
            // good ones. Not DB::transaction: Laravel keeps every committed
            // nested transaction until the outer commit and walks that list
            // on each one, which made 800 rows take 25 seconds.
            DB::statement('SAVEPOINT import_product');

            try {
                [$categoryId, $created] = $this->category($members, $product);
                [$data, $lines] = $product === null
                    ? $this->newProduct($members, $categoryId, $business)
                    : $this->changedProduct($product, $members, $matches, $categoryId, $mayChangeCosts, $business->base_currency);
                $saved = $this->save->save($product, $data, $mayChangeCosts);
                DB::statement('RELEASE SAVEPOINT import_product');

                $categoriesCreated += $created;
                $status = $saved->created ? 'created' : ($saved->changed() ? 'updated' : 'unchanged');

                foreach ($members as $row) {
                    $outcomes[$row->line] = $this->outcome($row, $status, $saved->product->name);
                }
            } catch (ValidationException $e) {
                DB::statement('ROLLBACK TO SAVEPOINT import_product');
                $this->failGroup($members, $e, $lines, $product, $outcomes);
            } catch (CategoryArchived $e) {
                DB::statement('ROLLBACK TO SAVEPOINT import_product');
                $this->failGroup($members, ValidationException::withMessages(['category' => $e->getMessage()]), [], $product, $outcomes, ImportColumns::CATEGORY, $e->row);
            } catch (QueryException) {
                DB::statement('ROLLBACK TO SAVEPOINT import_product');

                foreach ($members as $row) {
                    $outcomes[$row->line] = $this->outcome($row, 'error', $row->name ?? $product?->name, null, __('This row could not be saved. Check it and upload it again.'));
                }
            }
        }

        ksort($outcomes);

        return new ImportResult(array_values($outcomes), [], $header, $categoriesCreated, $costsIgnored);
    }

    /**
     * Finds each row's item: by SKU, else by any of its barcodes.
     *
     * @param  list<ImportRow>  $rows
     * @return array{0: list<ImportRow>, 1: array<int, ProductVariant>}
     */
    private function match(array $rows): array
    {
        $matches = [];

        foreach ($rows as $index => $row) {
            if ($row->error !== null) {
                continue;
            }

            $variant = $row->sku === null ? null : ProductVariant::query()
                ->whereRaw('upper(sku) = upper(?)', [$row->sku])
                ->whereNull('archived_at')
                ->first();

            $candidates = $row->packBarcode === null ? $row->barcodes : [...$row->barcodes, $row->packBarcode];

            if ($variant === null && $candidates !== []) {
                $variantId = VariantBarcode::query()->whereIn('barcode', $candidates)->value('variant_id');
                $variant = is_string($variantId) ? ProductVariant::query()->whereKey($variantId)->whereNull('archived_at')->first() : null;
            }

            if ($variant === null) {
                continue;
            }

            $product = Product::query()->whereKey($variant->product_id)->first();

            if ($product === null || $product->archived_at !== null) {
                $rows[$index] = $row->withError(ImportColumns::SKU, __('This item\'s product is archived. Restore it first.'));

                continue;
            }

            $variant->setRelation('product', $product);
            $matches[$row->line] = $variant;
        }

        return [$rows, $matches];
    }

    /**
     * Two rows may not change the same item, or use the same SKU or
     * barcode.
     *
     * @param  list<ImportRow>  $rows
     * @param  array<int, ProductVariant>  $matches
     * @return list<ImportRow>
     */
    private function checkDuplicates(array $rows, array $matches): array
    {
        $items = [];
        $skus = [];
        $barcodes = [];

        foreach ($rows as $index => $row) {
            if ($row->error !== null) {
                continue;
            }

            $variant = $matches[$row->line] ?? null;

            if ($variant !== null && isset($items[$variant->id])) {
                $rows[$index] = $row->withError(ImportColumns::SKU, __('Another row of the file changes this item (row :line).', ['line' => $items[$variant->id]]));

                continue;
            }

            $sku = $row->sku === null ? null : mb_strtoupper($row->sku);

            if ($sku !== null && isset($skus[$sku])) {
                $rows[$index] = $row->withError(ImportColumns::SKU, __('Another row of the file uses this SKU (row :line).', ['line' => $skus[$sku]]));

                continue;
            }

            $own = $row->packBarcode === null ? $row->barcodes : [...$row->barcodes, $row->packBarcode];
            $taken = array_values(array_filter($own, fn (string $barcode): bool => isset($barcodes[$barcode])));

            if ($taken !== []) {
                $column = in_array($taken[0], $row->barcodes, true) ? ImportColumns::BARCODES : ImportColumns::PACK_BARCODE;
                $rows[$index] = $row->withError($column, __('Another row of the file uses this barcode (row :line).', ['line' => $barcodes[$taken[0]]]));

                continue;
            }

            if ($variant !== null) {
                $items[$variant->id] = $row->line;
            }

            if ($sku !== null) {
                $skus[$sku] = $row->line;
            }

            foreach ($own as $barcode) {
                $barcodes[$barcode] = $row->line;
            }
        }

        return $rows;
    }

    /**
     * Rows into products: new products by name, changes by product. Rows
     * with errors stay apart.
     *
     * @param  list<ImportRow>  $rows
     * @param  array<int, ProductVariant>  $matches
     * @return array{rows: list<ImportRow>, products: list<array{product: Product|null, rows: list<ImportRow>}>}
     */
    private function group(array $rows, array $matches, string $retailLabel, string $retailId, string $baseCurrency): array
    {
        /** @var array<string, list<ImportRow>> $new */
        $new = [];
        /** @var array<string, array{product: Product, rows: list<ImportRow>}> $changed */
        $changed = [];
        $order = [];

        foreach ($rows as $index => $row) {
            if ($row->error !== null) {
                continue;
            }

            $variant = $matches[$row->line] ?? null;

            if ($variant !== null) {
                $product = $variant->product;
                $changed[$product->id] ??= ['product' => $product, 'rows' => []];
                $changed[$product->id]['rows'][] = $row;
                $order['p:'.$product->id] ??= $row->line;

                continue;
            }

            if ($row->name === null) {
                $rows[$index] = $row->withError(ImportColumns::NAME, __('A new product needs a name.'));

                continue;
            }

            if ($row->openPrice !== true && ! isset($row->prices[$retailId][$baseCurrency])) {
                $rows[$index] = $row->withError($retailLabel, __('A new product needs a Retail price in :currency.', ['currency' => $baseCurrency]));

                continue;
            }

            if ($row->packName !== null && $row->packSize === null) {
                $rows[$index] = $row->withError(ImportColumns::PACK_SIZE, __('Enter how many units are in the pack.'));

                continue;
            }

            $key = mb_strtolower($row->name);
            $new[$key][] = $row;
            $order['n:'.$key] ??= $row->line;
        }

        // Rows of one new product each need their own variant name.
        foreach ($new as $key => $members) {
            if (count($members) < 2) {
                continue;
            }

            $names = array_map(fn (ImportRow $row): string => mb_strtolower($row->variant ?? ''), $members);

            if (in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
                foreach ($rows as $index => $row) {
                    if (in_array($row, $members, true)) {
                        $rows[$index] = $row->withError(ImportColumns::VARIANT, __('Rows of the same product each need their own variant name.'));
                    }
                }

                unset($new[$key], $order['n:'.$key]);
            }
        }

        asort($order);
        $products = [];

        foreach (array_keys($order) as $key) {
            $products[] = str_starts_with($key, 'p:')
                ? $changed[substr($key, 2)]
                : ['product' => null, 'rows' => $new[substr($key, 2)]];
        }

        return ['rows' => $rows, 'products' => $products];
    }

    /**
     * The category named in the rows, created when the business has none of
     * that name. Null means "leave it" for a change and "none" for a new
     * product.
     *
     * @param  list<ImportRow>  $rows
     * @return array{0: string|null, 1: int} The category id and whether one was created.
     */
    private function category(array $rows, ?Product $product): array
    {
        $name = null;
        $line = 0;

        foreach ($rows as $row) {
            if ($row->category !== null) {
                $name = $row->category;
                $line = $row->line;
            }
        }

        if ($name === null) {
            return [$product?->category_id, 0];
        }

        $category = Category::query()->whereRaw('lower(name) = lower(?)', [$name])->first();

        if ($category !== null && $category->archived_at !== null) {
            throw new CategoryArchived(__('The category ":name" is archived. Restore it or choose another.', ['name' => $category->name]), $line);
        }

        if ($category !== null) {
            return [$category->id, 0];
        }

        return [Category::query()->create(['name' => $name])->id, 1];
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return array{0: ProductData, 1: array<int, int>} The product and each variant's row number by its index.
     */
    private function newProduct(array $rows, ?string $categoryId, Business $business): array
    {
        $first = $rows[0];
        $variants = [];
        $lines = [];

        foreach ($rows as $index => $row) {
            $variants[] = new VariantData(
                id: null,
                name: $row->variant,
                sku: $row->sku,
                barcodes: $row->barcodes,
                cost: $row->cost,
                prices: $row->prices,
                unit: $row->unit ?? Unit::Each,
                openPrice: $row->openPrice ?? false,
                packs: $row->packName === null ? [] : [new PackData(
                    id: null,
                    name: $row->packName,
                    factor: $this->factor($row, $row->unit ?? Unit::Each),
                    sold: true,
                    bought: true,
                    barcodes: $row->packBarcode === null ? [] : [$row->packBarcode],
                    prices: $row->packPrices,
                )],
            );
            $lines[$index] = $row->line;
        }

        return [new ProductData(
            name: (string) $first->name,
            categoryId: $categoryId,
            description: null,
            taxCategory: $business->vat_registered ? ($first->taxCategory ?? TaxCategory::Standard) : TaxCategory::Standard,
            availableForSale: true,
            variants: $variants,
            tileColour: null,
            tileShape: 'square',
            tileImage: false,
        ), $lines];
    }

    /**
     * The product as it is, with the rows' filled cells laid over the items
     * they match. Shop prices, other variants and packs stay as they are.
     *
     * @param  list<ImportRow>  $rows
     * @param  array<int, ProductVariant>  $matches
     * @return array{0: ProductData, 1: array<int, int>}
     */
    private function changedProduct(Product $product, array $rows, array $matches, ?string $categoryId, bool $mayChangeCosts, string $baseCurrency): array
    {
        $product->load(['variants.prices', 'variants.shopPrices', 'variants.barcodes', 'variants.packs.prices', 'variants.packs.shopPrices', 'variants.packs.barcodes']);
        $byVariant = [];

        foreach ($rows as $row) {
            $byVariant[$matches[$row->line]->id] = $row;
        }

        $name = $product->name;
        $taxCategory = $product->tax_category;
        $variants = [];
        $lines = [];

        foreach ($product->variants->values() as $index => $variant) {
            $row = $byVariant[$variant->id] ?? null;
            $single = self::barcodesOf($variant->barcodes);
            $own = $single;
            $packs = [];

            foreach ($variant->packs as $pack) {
                $packBarcodes = self::barcodesOf($pack->barcodes);
                $own = [...$own, ...$packBarcodes];
                $packs[] = new PackData(
                    id: $pack->id,
                    name: $pack->name,
                    factor: (string) BigDecimal::of($pack->factor)->strippedOfTrailingZeros(),
                    sold: $pack->sold,
                    bought: $pack->bought,
                    barcodes: $packBarcodes,
                    prices: self::typed($pack->prices),
                    shopPrices: self::byShop($pack->shopPrices),
                );
            }

            if ($row === null) {
                $variants[] = new VariantData(
                    id: $variant->id,
                    name: $variant->name,
                    sku: $variant->sku,
                    barcodes: $single,
                    cost: $variant->cost_minor === null ? null : Money::ofMinor($variant->cost_minor, $baseCurrency),
                    prices: self::typed($variant->prices),
                    unit: $variant->unit,
                    openPrice: $variant->open_price,
                    packs: $packs,
                    shopPrices: self::byShop($variant->shopPrices),
                );

                continue;
            }

            $name = $row->name ?? $name;
            $taxCategory = $row->taxCategory ?? $taxCategory;
            $unit = $row->unit ?? $variant->unit;

            if ($row->packName !== null) {
                $packs = $this->withPack($packs, $row, $unit, $own);
            }

            $variants[] = new VariantData(
                id: $variant->id,
                name: $row->variant ?? $variant->name,
                // A SKU matched whatever the case stays as it is stored.
                sku: $row->sku === null || mb_strtoupper($row->sku) === mb_strtoupper($variant->sku) ? $variant->sku : $row->sku,
                barcodes: [...$single, ...array_values(array_diff($row->barcodes, $own))],
                cost: $mayChangeCosts && $row->cost !== null
                    ? $row->cost
                    : ($variant->cost_minor === null ? null : Money::ofMinor($variant->cost_minor, $baseCurrency)),
                prices: self::merged(self::typed($variant->prices), $row->prices),
                unit: $unit,
                openPrice: $row->openPrice ?? $variant->open_price,
                packs: $packs,
                shopPrices: self::byShop($variant->shopPrices),
            );
            $lines[$index] = $row->line;
        }

        return [new ProductData(
            name: $name,
            categoryId: $categoryId,
            description: $product->description,
            taxCategory: $taxCategory,
            availableForSale: $product->available_for_sale,
            variants: $variants,
            tileColour: $product->tile_colour,
            tileShape: $product->tile_shape,
            tileImage: $product->tile_image,
        ), $lines];
    }

    /**
     * Updates the pack of that name (whatever the case) or adds it.
     *
     * @param  list<PackData>  $packs
     * @param  list<string>  $own  The variant's barcodes, single and packs.
     * @return list<PackData>
     */
    private function withPack(array $packs, ImportRow $row, Unit $unit, array $own): array
    {
        $name = (string) $row->packName;
        $barcodes = $row->packBarcode === null || in_array($row->packBarcode, $own, true) ? [] : [$row->packBarcode];

        foreach ($packs as $index => $pack) {
            if (mb_strtolower($pack->name) === mb_strtolower($name)) {
                $packs[$index] = new PackData(
                    id: $pack->id,
                    name: $pack->name,
                    factor: $row->packSize === null ? $pack->factor : $this->factor($row, $unit),
                    sold: $pack->sold,
                    bought: $pack->bought,
                    barcodes: [...$pack->barcodes, ...$barcodes],
                    prices: self::merged($pack->prices, $row->packPrices),
                    shopPrices: $pack->shopPrices,
                );

                return $packs;
            }
        }

        if ($row->packSize === null) {
            throw ValidationException::withMessages(['pack_size' => __('Enter how many units are in the pack.')]);
        }

        $packs[] = new PackData(null, $name, $this->factor($row, $unit), true, true, $barcodes, $row->packPrices);

        return $packs;
    }

    /**
     * The pack size as a factor of the unit; refused as the form refuses it.
     */
    private function factor(ImportRow $row, Unit $unit): string
    {
        $size = (string) $row->packSize;

        if (! $unit->accepts($size) || BigDecimal::of($size)->isEqualTo(1)) {
            throw ValidationException::withMessages(['pack_size' => __('Enter how many units are in the pack, other than 1: a whole number for items sold each, up to 3 decimals by weight or volume.')]);
        }

        return $size;
    }

    /**
     * Marks the rows of a product that could not be saved: the row the
     * problem is on gets its message, the others say why they were left.
     *
     * @param  list<ImportRow>  $rows
     * @param  array<int, int>  $lines  Each variant's row number by its index.
     * @param  array<int, array{line: int, status: string, product: string|null, column: string|null, message: string|null}>  $outcomes
     */
    private function failGroup(array $rows, ValidationException $e, array $lines, ?Product $product, array &$outcomes, ?string $column = null, ?int $line = null): void
    {
        $line ??= $rows[0]->line;
        $message = __('This row could not be saved.');

        foreach ($e->errors() as $field => $messages) {
            $first = is_array($messages) ? ($messages[0] ?? null) : null;
            $message = is_string($first) ? $first : $message;

            if (preg_match('/^variants\.(\d+)\.(.+)$/', $field, $m) === 1) {
                $line = $lines[(int) $m[1]] ?? $line;
                $column ??= self::columnFor($m[2]);
            } elseif ($field === 'pack_size') {
                $column ??= ImportColumns::PACK_SIZE;
            }

            break;
        }

        foreach ($rows as $row) {
            $outcomes[$row->line] = $row->line === $line
                ? $this->outcome($row, 'error', $row->name ?? $product?->name, $column, $message)
                : $this->outcome($row, 'error', $row->name ?? $product?->name, null, __('Not imported: row :line of the same product has an error.', ['line' => $line]));
        }
    }

    private static function columnFor(string $field): ?string
    {
        return match (true) {
            $field === 'sku' => ImportColumns::SKU,
            $field === 'name' => ImportColumns::VARIANT,
            str_starts_with($field, 'barcodes') => ImportColumns::BARCODES,
            str_contains($field, 'barcodes') => ImportColumns::PACK_BARCODE,
            str_contains($field, 'factor') => ImportColumns::PACK_SIZE,
            str_starts_with($field, 'packs') => ImportColumns::PACK_NAME,
            default => null,
        };
    }

    /**
     * @return array{line: int, status: string, product: string|null, column: string|null, message: string|null}
     */
    private function outcome(ImportRow $row, string $status, ?string $product, ?string $column = null, ?string $message = null): array
    {
        if ($status === 'error' && $column === null && $message === null && $row->error !== null) {
            $column = $row->error['column'];
            $message = $row->error['message'];
        }

        return ['line' => $row->line, 'status' => $status, 'product' => $product, 'column' => $column, 'message' => $message];
    }

    private function productName(?ProductVariant $variant): ?string
    {
        $product = $variant?->product;

        return $product instanceof Product ? $product->name : null;
    }

    /**
     * The prices with the row's typed ones laid over them.
     *
     * @param  array<string, array<string, Money>>  $prices
     * @param  array<string, array<string, Money>>  $changes
     * @return array<string, array<string, Money>>
     */
    private static function merged(array $prices, array $changes): array
    {
        foreach ($changes as $level => $byCurrency) {
            foreach ($byCurrency as $currency => $price) {
                $prices[$level][$currency] = $price;
            }
        }

        return $prices;
    }

    /**
     * @param  iterable<VariantBarcode>  $barcodes
     * @return list<string>
     */
    private static function barcodesOf(iterable $barcodes): array
    {
        $list = [];

        foreach ($barcodes as $barcode) {
            $list[] = $barcode->barcode;
        }

        return $list;
    }

    /**
     * @param  iterable<VariantPrice>  $prices
     * @return array<string, array<string, Money>>
     */
    private static function typed(iterable $prices): array
    {
        $typed = [];

        foreach ($prices as $price) {
            $typed[$price->price_level_id][$price->currency] = $price->price();
        }

        return $typed;
    }

    /**
     * @param  Collection<int, VariantPrice>  $prices
     * @return array<string, array<string, array<string, Money>>>
     */
    private static function byShop(Collection $prices): array
    {
        $byShop = [];

        foreach ($prices as $price) {
            if ($price->store_id !== null) {
                $byShop[$price->store_id][$price->price_level_id][$price->currency] = $price->price();
            }
        }

        return $byShop;
    }
}
