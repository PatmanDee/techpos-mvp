<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;

/*
| Helpers for the stock tests (ADR 0026, ADR 0027).
*/

/**
 * A product with one variant and a USD Retail price, ready to stock.
 *
 * @param  array<string, mixed>  $variant  extra variant columns (unit, track_stock, low_stock_at...)
 */
function stockItem(Business $business, string $name, string $sku, ?int $costMinor = null, array $variant = [], ?string $categoryId = null, ?string $barcode = null): ProductVariant
{
    return inBusiness($business, function () use ($name, $sku, $costMinor, $variant, $categoryId, $barcode) {
        $retail = PriceLevel::query()->where('key', 'retail')->sole();
        $product = Product::query()->forceCreate(['name' => $name, 'tax_category' => 'standard', 'available_for_sale' => true, 'category_id' => $categoryId]);
        $row = ProductVariant::query()->forceCreate([...['product_id' => $product->id, 'sku' => $sku, 'position' => 0, 'cost_minor' => $costMinor], ...$variant]);
        VariantPrice::query()->create(['variant_id' => $row->id, 'price_level_id' => $retail->id, 'currency' => 'USD', 'price_minor' => 100]);

        if ($barcode !== null) {
            VariantBarcode::query()->create(['variant_id' => $row->id, 'barcode' => $barcode]);
        }

        return $row;
    });
}

/**
 * The business's first shop.
 */
function firstShop(Business $business): Store
{
    return inBusiness($business, fn () => Store::query()->oldest()->oldest('id')->firstOrFail());
}

/**
 * A variant's level in a shop as stored, e.g. '-2.000', or null when it has
 * never moved there.
 */
function levelOf(Business $business, string $storeId, string $variantId): ?string
{
    return inBusiness($business, fn () => StockLevel::query()
        ->where('store_id', $storeId)
        ->where('variant_id', $variantId)
        ->first()?->quantity);
}

/**
 * A new person in the business whose role has back-office access and the
 * given permissions.
 *
 * @param  list<Permission>  $permissions
 */
function stockPerson(Business $business, array $permissions, string $name = 'Rudo Banda'): User
{
    $role = inBusiness($business, fn () => app(ManageRoles::class)->create(new RoleDefinition(
        name: 'Role '.$name,
        permissions: [Permission::AccessBackOffice, ...$permissions],
        maxDiscountPercent: '0',
        refundLimit: null,
    )));
    $person = User::factory()->create(['name' => $name]);
    $membership = addMember($business, $person);
    inBusiness($business, fn () => Membership::query()->whereKey($membership->id)->update(['role_id' => $role->id]));

    return $person;
}
