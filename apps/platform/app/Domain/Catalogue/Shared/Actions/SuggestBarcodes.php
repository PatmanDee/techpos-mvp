<?php

namespace App\Domain\Catalogue\Shared\Actions;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Shared\SharedName;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Tenancy\Models\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * MIG-01, ADR 0023: a business's saved product suggests its manufacturers'
 * GS1 barcodes to the shared catalogue, unless the owner turned that off.
 * Called by SaveProduct, so the product form and the CSV import both
 * suggest, inside their transaction: a save rolled back suggests nothing.
 *
 * - Only the single's barcodes; a pack's barcode names a case or a pack,
 *   not the product.
 * - One suggestion per business and barcode; a save that changes its name
 *   or category replaces it.
 * - A new or changed suggestion asks the database whether enough
 *   businesses now agree; if so, the entry is published and the operators'
 *   audit log says so, without naming any business.
 */
final readonly class SuggestBarcodes
{
    public function __construct(private PlatformAudit $audit) {}

    public function handle(Business $business, ProductData $data): void
    {
        if (! $business->shares_barcodes) {
            return;
        }

        $category = $data->categoryId === null ? null : Category::query()->whereKey($data->categoryId)->value('name');
        $rows = [];

        foreach ($data->variants as $variant) {
            $name = mb_substr(SharedName::forVariant($data->name, $variant->name ?? ''), 0, 255);

            foreach ($variant->barcodes as $barcode) {
                if (Barcode::isShareable($barcode)) {
                    $rows[$barcode] = [$barcode, $name, mb_substr(SharedName::key($name), 0, 255), is_string($category) ? $category : null];
                }
            }
        }

        if ($rows === []) {
            return;
        }

        $values = [];
        $bindings = [];

        foreach ($rows as [$barcode, $name, $key, $categoryName]) {
            $values[] = '(?, ?, ?, ?, ?, ?, now(), now())';
            array_push($bindings, (string) Str::uuid7(), $business->id, $barcode, $name, $key, $categoryName);
        }

        $changed = DB::select(
            'insert into catalogue_suggestions (id, business_id, barcode, name, name_key, category_name, created_at, updated_at) values '
            .implode(', ', $values)
            .' on conflict (business_id, barcode) do update set name = excluded.name, name_key = excluded.name_key,'
            .' category_name = excluded.category_name, updated_at = excluded.updated_at'
            .' where (catalogue_suggestions.name, catalogue_suggestions.category_name) is distinct from (excluded.name, excluded.category_name)'
            .' returning barcode',
            $bindings,
        );

        foreach ($changed as $row) {
            $this->publishIfAgreed(is_object($row) && isset($row->barcode) && is_string($row->barcode) ? $row->barcode : '');
        }
    }

    private function publishIfAgreed(string $barcode): void
    {
        $published = DB::selectOne(
            'select published_name, businesses from catalogue_publish_agreed(?, ?, ?)',
            [(string) Str::uuid7(), $barcode, config()->integer('pos.shared_catalogue.agreement')],
        );

        if (is_object($published) && isset($published->published_name, $published->businesses)) {
            $this->audit->record(null, 'catalogue.agreed', after: [
                'barcode' => $barcode,
                'name' => $published->published_name,
                'businesses' => $published->businesses,
            ]);
        }
    }
}
