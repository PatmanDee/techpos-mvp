<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Identity\SystemRole;
use App\Http\Controllers\Admin\ClientController;
use App\Http\Controllers\Business\CategoryController;
use App\Http\Controllers\Business\DeviceController;
use App\Http\Controllers\Business\EmployeeController;
use App\Http\Controllers\Business\ProductImportController;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Lists that grow with the business come in pages, with the same pagination
| shape everywhere (page, last_page, per_page, total, from, to) so every
| table shows "Showing x to y of z" and the numbered pager.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * Asserts a list's page: how many rows it has and its pagination.
 */
function assertPage(Assert $page, string $rows, int $count, int $current, int $total, int $perPage): Assert
{
    $lastPage = (int) ceil($total / $perPage);
    $from = ($current - 1) * $perPage + 1;

    return $page
        ->has($rows, $count)
        ->where('pagination.page', $current)
        ->where('pagination.last_page', $lastPage)
        ->where('pagination.per_page', $perPage)
        ->where('pagination.total', $total)
        ->where('pagination.from', $from)
        ->where('pagination.to', $from + $count - 1);
}

it('shows employees in pages', function () {
    $perPage = EmployeeController::PER_PAGE;

    // The owner plus enough staff to spill onto a second page.
    foreach (range(1, $perPage) as $i) {
        addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    }

    $this->get(route('business.employees.index'))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'employees', $perPage, 1, $perPage + 1, $perPage)
            ->where('employees.0.name', 'Tendai Moyo'));

    $this->get(route('business.employees.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'employees', 1, 2, $perPage + 1, $perPage));
});

it('shows devices in pages', function () {
    $perPage = DeviceController::PER_PAGE;

    foreach (range(1, $perPage + 1) as $i) {
        addDevice($this->business, sprintf('POS%02d', $i));
    }

    $this->get(route('business.devices.index'))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'devices', $perPage, 1, $perPage + 1, $perPage)
            ->where('devices.0.code', 'POS01'));

    $this->get(route('business.devices.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'devices', 1, 2, $perPage + 1, $perPage)
            ->where('devices.0.code', sprintf('POS%02d', $perPage + 1)));
});

it('shows categories in pages', function () {
    $perPage = CategoryController::PER_PAGE;

    inBusiness($this->business, function () use ($perPage) {
        foreach (range(1, $perPage + 1) as $i) {
            Category::query()->create(['name' => sprintf('Category %02d', $i)]);
        }
    });

    $this->get(route('business.categories.index'))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'categories', $perPage, 1, $perPage + 1, $perPage)
            ->where('categories.0.name', 'Category 01'));

    $this->get(route('business.categories.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'categories', 1, 2, $perPage + 1, $perPage)
            ->where('categories.0.name', sprintf('Category %02d', $perPage + 1)));
});

it('shows every past import in pages, newest first', function () {
    $perPage = ProductImportController::PER_PAGE;

    inBusiness($this->business, function () use ($perPage) {
        foreach (range(1, $perPage + 1) as $i) {
            $this->travel(1)->minutes();
            ProductImport::query()->create(['file_name' => sprintf('file-%02d.csv', $i), 'status' => ProductImport::PREVIEWED]);
        }
    });

    $this->get(route('business.products.import.index'))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'imports', $perPage, 1, $perPage + 1, $perPage)
            ->where('imports.0.file_name', sprintf('file-%02d.csv', $perPage + 1)));

    $this->get(route('business.products.import.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'imports', 1, 2, $perPage + 1, $perPage)
            ->where('imports.0.file_name', 'file-01.csv'));
});

it('shows the console clients in pages, keeping the filter counts for all of them', function () {
    $perPage = ClientController::PER_PAGE;
    $operator = operator();
    $operator->save();

    // The business from beforeEach plus enough to spill onto a second page.
    foreach (range(1, $perPage) as $i) {
        createBusiness(sprintf('Shop %02d', $i), sprintf('S%03d', $i));
    }

    $this->actingAs($operator)
        ->get(route('admin.clients.index'))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'clients', $perPage, 1, $perPage + 1, $perPage)
            ->where('counts.all', $perPage + 1));

    $this->actingAs($operator)
        ->get(route('admin.clients.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => assertPage($page, 'clients', 1, 2, $perPage + 1, $perPage));
});

it('gives the shared catalogue lists the full pagination shape', function () {
    $operator = operator();
    $operator->save();

    $this->actingAs($operator)
        ->get(route('admin.catalogue.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('pagination', fn (Assert $p) => $p->hasAll(['page', 'last_page', 'per_page', 'total', 'from', 'to'])));

    $this->actingAs($operator)
        ->get(route('admin.catalogue.suggestions'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('pagination', fn (Assert $p) => $p->hasAll(['page', 'last_page', 'per_page', 'total', 'from', 'to'])));
});

it('sends a page past the end to the last page instead of an empty list', function () {
    $this->get(route('business.employees.index', ['page' => 99]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('employees', 1)
            ->where('pagination.page', 1));
});
