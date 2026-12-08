<?php

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Shared\SharedName;

/*
| MIG-01, ADR 0023: the shared barcode catalogue's pure rules.
|
| - Only GS1 numbers a manufacturer registered are shared: restricted
|   circulation codes (a shop's own or a scale's, GS1 prefix 2, UPC 2 and 4,
|   EAN-8 0 and 2) and codes that are not GS1 numbers never are.
| - Names agree when their keys match: lower case, punctuation and repeated
|   spaces removed, and a number joined to the unit after it.
| - The prefilled name is brand, name and size, each once.
*/

it('shares only manufacturers\' GS1 numbers', function (string $barcode, bool $shared) {
    expect(Barcode::isShareable($barcode))->toBe($shared);
})->with([
    'EAN-13' => ['6001234567899', true],
    'EAN-13 restricted (shop or scale)' => ['2001234567893', false],
    'EAN-8' => ['95012346', true],
    'EAN-8 restricted 0' => ['04012344', false],
    'EAN-8 restricted 2' => ['24012348', false],
    'UPC-A' => ['036000291452', true],
    'UPC-A restricted 2' => ['200000000011', false],
    'UPC-A restricted 4' => ['400000000015', false],
    'GTIN-14' => ['16001234567896', true],
    'GTIN-14 restricted' => ['12000000000012', false],
    'wrong check digit' => ['6001234567890', false],
    'shop code' => ['SHOP-001', false],
    'ten digits' => ['1234567890', false],
]);

it('compares names by their key', function (string $name, string $key) {
    expect(SharedName::key($name))->toBe($key);
})->with([
    ['Coca-Cola 2L', 'coca cola 2l'],
    ['  coca cola   2 l ', 'coca cola 2l'],
    ['COCA COLA (2 L)', 'coca cola 2l'],
    ['Mazoe Orange Crush 1.5 L', 'mazoe orange crush 1 5l'],
    ['Mazoe Orange Crush 1,5L', 'mazoe orange crush 1 5l'],
    ['Lacto 500 ml x 2', 'lacto 500ml x 2'],
    ['Crème Soda', 'crème soda'],
]);

it('names a variant after its product, then the variant', function () {
    expect(SharedName::forVariant('Cement', ''))->toBe('Cement')
        ->and(SharedName::forVariant('Cement', '50kg'))->toBe('Cement 50kg')
        ->and(SharedName::forVariant('  Cement ', ' 50kg '))->toBe('Cement 50kg');
});

it('prefills brand, name and size, each once', function (string $name, ?string $brand, ?string $size, string $prefill) {
    expect(SharedName::prefill($name, $brand, $size))->toBe($prefill);
})->with([
    ['Orange Crush', 'Mazoe', '2L', 'Mazoe Orange Crush 2L'],
    ['Mazoe Orange Crush', 'Mazoe', '2L', 'Mazoe Orange Crush 2L'],
    ['Mazoe Orange Crush 2L', 'Mazoe', '2 L', 'Mazoe Orange Crush 2L'],
    ['Cement', null, null, 'Cement'],
    ['Cement', '', '50kg', 'Cement 50kg'],
]);
