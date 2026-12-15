<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Credit\Actions\SetOpeningBalance;
use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Credit\CreditTerms;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Identity\Models\Membership;
use App\Domain\Stock\Actions\AdjustStock;
use App\Domain\Stock\Actions\RunStockCount;
use App\Domain\Stock\AdjustmentMode;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\CountKind;
use App\Domain\Stock\Data\AdjustmentData;
use App\Domain\Stock\Data\AdjustmentLineData;
use App\Domain\Stock\Data\CountData;
use App\Domain\Stock\Data\CountEntryData;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tickets\Models\OpenTicket;
use App\Domain\Tickets\Models\OpenTicketVersion;
use App\Domain\Wallet\Actions\AdjustWallet;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/*
| ADR 0012, ADR 0025 section 7: what a till downloads. Every stream lists its
| columns, is filtered on the device token's business (and shop, for shop
| prices and rates), and never carries a cost price or a server-only secret.
| PowerSync reads the database past row-level security, so these filters are
| the download side of tenant isolation. Each query is run against
| PostgreSQL here so a renamed column fails a test, not a till.
*/

/**
 * @return array<string, array{query: string, auto_subscribe?: bool}>
 */
function syncStreams(): array
{
    $config = Yaml::parseFile(base_path('../../infra/powersync/sync-config.yaml'));

    return $config['streams'];
}

/**
 * The table a stream reads, from "FROM <table>".
 */
function streamTable(string $query): string
{
    preg_match('/\bFROM\s+([a-z_]+)/i', $query, $match);

    return $match[1] ?? '';
}

/**
 * The columns a stream selects, from "SELECT a, b, "key" FROM".
 *
 * @return list<string>
 */
function streamColumns(string $query): array
{
    preg_match('/^\s*SELECT\s+(.+?)\s+FROM\s/is', $query, $match);

    return array_map(fn (string $c): string => trim($c, " \"\n"), explode(',', $match[1] ?? ''));
}

/**
 * Runs a stream's query as PostgreSQL would for one device, with the token's
 * parameters bound in, inside the business's row-level security context.
 *
 * @return list<array<string, mixed>>
 */
function runStream(string $query, string $businessId, string $storeId): array
{
    $sql = strtr($query, [
        "auth.parameter('business_id')" => ':business_id',
        "auth.parameter('store_id')" => ':store_id',
    ]);
    $bindings = array_filter(
        ['business_id' => $businessId, 'store_id' => $storeId],
        fn (string $name): bool => str_contains($sql, ':'.$name),
        ARRAY_FILTER_USE_KEY,
    );

    return array_map(fn (object $row): array => (array) $row, DB::select($sql, $bindings));
}

/** The catalogue a till needs to sell offline (ADR 0025 section 7). */
const CATALOGUE_TABLES = [
    'businesses', 'categories', 'products', 'product_variants', 'variant_barcodes', 'variant_packs',
    'variant_prices', 'price_levels', 'tax_rates', 'exchange_rates', 'payment_methods',
    'payment_method_prices', 'payment_fee_rules', 'imtt_rates', 'product_images',
];

/** Never on a device: costs, PIN lookups, storage paths, who did what. */
const SERVER_ONLY_COLUMNS = [
    'cost_minor', 'unit_cost_minor', 'pin_lookup', 'path', 'thumb_path', 'set_by_user_id', 'uploaded_by_user_id', 'tin', 'address',
];

it('streams the catalogue a till needs', function () {
    $tables = collect(syncStreams())->map(fn (array $s): string => streamTable($s['query']))->unique()->values()->all();

    expect($tables)->toContain(...CATALOGUE_TABLES);
});

it('lists the columns of every catalogue stream', function () {
    foreach (syncStreams() as $name => $stream) {
        if (! in_array(streamTable($stream['query']), CATALOGUE_TABLES, true)) {
            continue;
        }

        expect($stream['query'])->not->toMatch('/SELECT\s+\*/i', "Stream {$name} must list its columns.");
    }
});

it('never sends a cost price or a server-only column to a till', function () {
    foreach (syncStreams() as $name => $stream) {
        // ADR 0031: a customer's own TIN goes on their receipt, so the till has it.
        $serverOnly = streamTable($stream['query']) === 'customers'
            ? array_values(array_diff(SERVER_ONLY_COLUMNS, ['tin']))
            : SERVER_ONLY_COLUMNS;

        expect(streamColumns($stream['query']))
            ->not->toContain(...$serverOnly)
            ->and(streamTable($stream['query']))->not->toBe('users', "Stream {$name} must not sync users.");
    }
});

it('filters every stream on the device token business, except the national VAT and IMTT rates', function () {
    foreach (syncStreams() as $name => $stream) {
        $query = $stream['query'];

        match (streamTable($query)) {
            'tax_rates', 'imtt_rates' => expect($query)->not->toContain('WHERE'),
            'businesses' => expect($query)->toContain("WHERE id = auth.parameter('business_id')"),
            default => expect(str_contains($query, "business_id = auth.parameter('business_id')"))->toBeTrue("Stream {$name} must be filtered on the business."),
        };
    }
});

it('keeps the PowerSync publication in step with the streams', function () {
    $sql = (string) file_get_contents(base_path('../../infra/powersync/publication.sql'));
    preg_match('/SET TABLE\s+(.+?);/is', $sql, $publication);
    preg_match('/GRANT SELECT ON\s+(.+?)\s+TO powersync_role/is', $sql, $grant);
    $split = fn (string $list): array => collect(explode(',', $list))->map(fn (string $t): string => trim($t))->filter()->sort()->values()->all();

    $streamed = collect(syncStreams())->map(fn (array $s): string => streamTable($s['query']))->unique()->sort()->values()->all();

    expect($split($publication[1] ?? ''))->toBe($streamed)
        ->and($split($grant[1] ?? ''))->toBe($streamed);
});

it('runs every stream against the database', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');
    $store = inBusiness($business, fn () => Store::query()->sole());

    inBusiness($business, function () use ($business, $store) {
        foreach (syncStreams() as $stream) {
            // A column that does not exist fails here.
            runStream($stream['query'], $business->id, $store->id);
        }
    });

    expect(true)->toBeTrue();
});

it('sends a till its business prices and its own shop prices, not another shop', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    [$mbare, $avondale, $variantId] = inBusiness($business, function () use ($business) {
        $mbare = Store::query()->sole();
        $avondale = Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']);
        $retail = PriceLevel::query()->where('key', 'retail')->sole();
        $now = now();
        $productId = (string) Str::uuid7();
        $variantId = (string) Str::uuid7();

        DB::table('products')->insert(['id' => $productId, 'business_id' => $business->id, 'name' => 'Cement', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_variants')->insert(['id' => $variantId, 'business_id' => $business->id, 'product_id' => $productId, 'sku' => 'CEM', 'cost_minor' => 200, 'created_at' => $now, 'updated_at' => $now]);

        foreach ([null => 240, $mbare->id => 250, $avondale->id => 260] as $storeId => $minor) {
            DB::table('variant_prices')->insert([
                'id' => (string) Str::uuid7(), 'business_id' => $business->id, 'variant_id' => $variantId,
                'price_level_id' => $retail->id, 'store_id' => $storeId === '' ? null : $storeId,
                'currency' => 'USD', 'price_minor' => $minor, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ([null => '40', $mbare->id => '41', $avondale->id => '42'] as $storeId => $rate) {
            DB::table('exchange_rates')->insert([
                'id' => (string) Str::uuid7(), 'business_id' => $business->id, 'store_id' => $storeId === '' ? null : $storeId,
                'currency' => 'ZWG', 'rate' => $rate, 'effective_at' => $now, 'created_at' => $now,
            ]);
        }

        return [$mbare, $avondale, $variantId];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $mbare->id))
        ->all());

    $prices = collect($download('variant_prices'));
    $rates = collect($download('exchange_rates'));
    $variants = $download('product_variants');

    expect($prices->pluck('price_minor')->sort()->values()->all())->toBe([240, 250])
        ->and($prices->pluck('store_id')->all())->not->toContain($avondale->id)
        ->and($rates->pluck('rate')->sort()->values()->all())->toBe(['40.000000', '41.000000'])
        ->and($variants)->toHaveCount(1)
        ->and($variants[0])->not->toHaveKey('cost_minor')
        ->and($variants[0]['id'])->toBe($variantId);
});

it('leaves archived catalogue rows off the till', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');
    $store = inBusiness($business, fn () => Store::query()->sole());

    inBusiness($business, function () use ($business) {
        $now = now();
        DB::table('categories')->insert([
            ['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'name' => 'Drinks', 'created_at' => $now, 'updated_at' => $now, 'archived_at' => null],
            ['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'name' => 'Old', 'created_at' => $now, 'updated_at' => $now, 'archived_at' => $now],
        ]);
    });

    $categories = inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === 'categories')
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $store->id))
        ->pluck('name')->all());

    expect($categories)->toBe(['Drinks']);
});

it('sends staff names for the unlock screen without the users table', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');
    $store = inBusiness($business, fn () => Store::query()->sole());
    $owner = inBusiness($business, fn () => DB::table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')->value('users.name'));

    $members = inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === 'memberships')
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $store->id))
        ->all());

    expect($members)->toHaveCount(1)
        ->and($members[0]['display_name'])->toBe($owner)
        ->and($members[0])->not->toHaveKey('pin_lookup');
});

it('sends a till its own shop\'s stock levels and adjustments, never costs or another shop (ADR 0027 part 8)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');
    $owner = inBusiness($business, fn () => Membership::query()->sole());
    $bread = stockItem($business, 'Bread', 'BRD', costMinor: 150);

    [$mbare, $avondale] = inBusiness($business, function () use ($bread, $owner) {
        $mbare = Store::query()->sole();
        $avondale = Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']);

        foreach ([$mbare, $avondale] as $shop) {
            app(AdjustStock::class)->handle(new AdjustmentData((string) Str::uuid7(), $shop->id, AdjustmentReason::Opening, null, [
                new AdjustmentLineData($bread->id, AdjustmentMode::Add, $shop->is($mbare) ? '5' : '9'),
            ]), $owner);
        }

        return [$mbare, $avondale];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $mbare->id))
        ->all());

    $levels = $download('stock_levels');
    $adjustments = $download('stock_adjustments');
    $lines = $download('stock_adjustment_lines');
    $variants = $download('product_variants');

    expect($levels)->toHaveCount(1)
        ->and($levels[0])->toMatchArray(['store_id' => $mbare->id, 'variant_id' => $bread->id, 'quantity' => '5.000'])
        ->and($adjustments)->toHaveCount(1)
        ->and($adjustments[0]['store_id'])->toBe($mbare->id)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]['quantity'])->toBe('5.000')
        ->and($lines[0])->not->toHaveKey('unit_cost_minor')
        ->and($variants[0])->toMatchArray(['track_stock' => true, 'low_stock_at' => null])
        ->and($download('businesses')[0]['negative_stock'])->toBe('warn')
        ->and(collect($levels)->pluck('store_id')->all())->not->toContain($avondale->id);
});

it('sends a till its own shop\'s open counts, their items and entries, never expected quantities, thresholds or costs (ADR 0029 part 4b)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');
    $owner = inBusiness($business, fn () => Membership::query()->sole());
    $bread = stockItem($business, 'Bread', 'BRD', costMinor: 150);

    [$mbare, $open, $posted] = inBusiness($business, function () use ($bread, $owner) {
        $mbare = Store::query()->sole();
        $avondale = Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']);
        $counts = app(RunStockCount::class);
        $count = fn (string $storeId) => $counts->start($counts->create(new CountData(
            (string) Str::uuid7(), $storeId, CountKind::Partial, [], [], [$bread->id], 20, true, '2', 500, 'Shelves first',
        ), $owner), $owner);

        $posted = $count($mbare->id);
        $counts->record($posted, new CountEntryData((string) Str::uuid7(), $bread->id, '4'), $owner);
        $counts->finish($posted, $owner);
        $counts->post($posted, $owner, 'USD');

        $open = $count($mbare->id);
        $counts->record($open, new CountEntryData((string) Str::uuid7(), $bread->id, '3'), $owner);
        $theirs = $count($avondale->id);
        $counts->record($theirs, new CountEntryData((string) Str::uuid7(), $bread->id, '9'), $owner);

        return [$mbare, $open, $posted];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $mbare->id))
        ->all());

    $counts = $download('stock_counts');
    $items = $download('stock_count_items');
    $entries = $download('stock_count_entries');

    expect($counts)->toHaveCount(1)
        ->and($counts[0])->toMatchArray(['id' => $open->id, 'number' => 2, 'status' => 'counting', 'blind' => true])
        ->and($counts[0])->not->toHaveKeys(['recount_over_quantity', 'recount_over_value_minor', 'scope'])
        ->and($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['count_id' => $open->id, 'variant_id' => $bread->id, 'round' => 1])
        ->and($entries)->toHaveCount(1)
        ->and($entries[0])->toMatchArray(['count_id' => $open->id, 'quantity' => '3.000'])
        ->and(collect([...$counts, ...$items, ...$entries])->pluck('count_id')->filter()->all())->not->toContain($posted->id);

    foreach (['stock_counts', 'stock_count_items', 'stock_count_entries'] as $table) {
        foreach (syncStreams() as $stream) {
            if (streamTable($stream['query']) === $table) {
                expect(streamColumns($stream['query']))->not->toContain('expected', 'variance', 'recount_over_quantity', 'recount_over_value_minor');
            }
        }
    }
});

it('sends a till its own shop\'s open and recently closed tickets with their versions, never another shop\'s or archived ones (ADR 0030)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    [$mbare, $open, $archived] = inBusiness($business, function () {
        $mbare = Store::query()->sole();
        $avondale = Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']);
        $ticket = function (string $storeId, ?string $archivedAt = null): OpenTicket {
            $ticket = OpenTicket::query()->forceCreate([
                'id' => (string) Str::uuid7(), 'store_id' => $storeId, 'number' => 1, 'status' => 'open',
                'device_created_at' => now(), 'archived_at' => $archivedAt,
            ]);
            OpenTicketVersion::query()->forceCreate([
                'id' => (string) Str::uuid7(), 'ticket_id' => $ticket->id, 'kind' => 'save', 'name' => 'Table 4',
                'currency' => 'USD', 'cart' => ['lines' => []], 'total_minor' => 0, 'occurred_at' => now(),
            ]);

            return $ticket;
        };

        $open = $ticket($mbare->id);
        $archived = $ticket($mbare->id, (string) now());
        $ticket($avondale->id);

        return [$mbare, $open, $archived];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $mbare->id))
        ->all());

    $tickets = $download('open_tickets');
    $versions = $download('open_ticket_versions');

    expect(collect($tickets)->pluck('id')->all())->toBe([$open->id])
        ->and($tickets[0])->not->toHaveKey('archived_at')
        ->and(collect($versions)->pluck('ticket_id')->all())->toBe([$open->id])
        ->and($versions[0])->toMatchArray(['name' => 'Table 4', 'total_minor' => 0])
        // ADR 0030 part 6b: the ticket a merge went into or a split came from.
        ->and($versions[0])->toHaveKey('related_ticket_id')
        ->and(collect($versions)->pluck('ticket_id')->all())->not->toContain($archived->id);
});

it('sends a till what it needs to find and attach a customer, never their email, address, notes or an erased customer (ADR 0031)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    [$store, $kept, $archived, $erased, $group] = inBusiness($business, function () {
        $customers = app(ManageCustomers::class);
        $add = fn (string $name, string $phone): Customer => $customers->create(
            new CustomerData(name: $name, phone: $phone, email: 'a@example.com', address: '1 Main St', tin: null, vatNumber: null, notes: 'Pays late', groupId: null, priceLevelId: null),
            messages: true,
            membershipId: null,
        );
        $group = CustomerGroup::query()->create(['name' => 'Builders']);
        $kept = $add('Rudo Chikwanha', '+263771234567');
        $kept->forceFill(['customer_group_id' => $group->id])->save();
        $archived = $add('Tendai Moyo', '+263772345678');
        $customers->archive($archived);
        $erased = $add('Farai Ncube', '+263773456789');
        $customers->erase($erased, null);

        return [Store::query()->sole(), $kept, $archived, $erased, $group];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $store->id))
        ->all());

    $customers = collect($download('customers'))->keyBy('id');
    $groups = $download('customer_groups');

    expect($customers->keys()->sort()->values()->all())->toBe(collect([$kept->id, $archived->id])->sort()->values()->all())
        ->and($customers[$kept->id])->toMatchArray([
            'name' => 'Rudo Chikwanha', 'phone' => '+263771234567', 'customer_group_id' => $group->id,
            'consents_details' => true, 'consents_messages' => true, 'archived_at' => null,
        ])
        ->and($customers[$kept->id])->not->toHaveKeys(['email', 'address', 'notes', 'erased_at'])
        ->and($customers[$archived->id]['archived_at'])->not->toBeNull()
        ->and($customers->keys())->not->toContain($erased->id)
        ->and(collect($groups)->pluck('name')->all())->toBe(['Builders']);
});

it('sends a till each customer\'s store credit per currency, and nothing about how it was made (ADR 0032)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    [$store, $rudo] = inBusiness($business, function () {
        $rudo = app(ManageCustomers::class)->create(new CustomerData('Rudo Chikwanha', '+263771234567'), true, null);
        app(AdjustWallet::class)->handle($rudo, Money::ofMinor(500, 'USD'), 'Opening balance', null, (string) Str::uuid7());
        app(AdjustWallet::class)->handle($rudo, Money::ofMinor(1200, 'ZWG'), 'Opening balance', null, (string) Str::uuid7());

        return [Store::query()->sole(), $rudo];
    });

    $balances = inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === 'wallet_balances')
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $store->id))
        ->sortBy('currency')->values()->all());

    expect(array_map(fn (array $b): array => [$b['customer_id'], $b['currency'], $b['balance_minor']], $balances))
        ->toBe([[$rudo->id, 'USD', 500], [$rudo->id, 'ZWG', 1200]])
        ->and($balances[0])->toHaveKey('last_entry_at')
        ->and(collect(syncStreams())->pluck('query')->implode(' '))->not->toContain('wallet_entries');
});

it('sends a till each customer\'s account balance and credit terms, never the entries, nor who paid (ADR 0033, ADR 0034)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    [$store, $rudo] = inBusiness($business, function () {
        $rudo = app(ManageCustomers::class)->create(new CustomerData('Rudo Chikwanha', '+263771234567'), true, null);
        app(UpdateCreditSettings::class)->handle($rudo, new CreditTerms(Money::ofMinor(5000, 'USD'), 30), null);
        app(SetOpeningBalance::class)->handle($rudo->refresh(), '35.00', '2026-11-01', null);

        return [Store::query()->sole(), $rudo];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $store->id))
        ->values()->all());

    $balances = $download('account_balances');
    $customer = collect($download('customers'))->firstWhere('id', $rudo->id);

    expect(array_map(fn (array $b): array => [$b['customer_id'], $b['currency'], $b['balance_minor']], $balances))->toBe([[$rudo->id, 'USD', 3500]])
        ->and($customer)->toMatchArray(['credit_enabled' => true, 'credit_currency' => 'USD', 'credit_limit_minor' => 5000, 'credit_terms_days' => 30])
        ->and(collect(syncStreams())->pluck('query')->implode(' '))->not->toContain('account_entries')
        ->and(accountPaymentStreamColumns())->not->toContain('customer_id')->not->toContain('account_minor')->not->toContain('reference');
});

it('sends a till its own shop\'s shifts, counts, cash events and account payments, and the notes and threshold to count with, never the server\'s results or flags (ADR 0034)', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    [$mbare, $avondale] = inBusiness($business, function () use ($business) {
        $mbare = Store::query()->sole();
        $avondale = Store::query()->create(['name' => 'Avondale', 'code' => 'AVD']);
        $owner = Membership::query()->sole();

        foreach ([$mbare, $avondale] as $store) {
            $device = addDevice($business, 'P'.$store->code, $store);
            $shiftId = (string) Str::uuid7();
            DB::table('shifts')->insert(['id' => $shiftId, 'business_id' => $business->id, 'store_id' => $store->id, 'device_id' => $device->id, 'opened_by_membership_id' => $owner->id, 'device_created_at' => now()]);
            $countId = (string) Str::uuid7();
            DB::table('shift_counts')->insert(['id' => $countId, 'business_id' => $business->id, 'shift_id' => $shiftId, 'kind' => 'open', 'store_id' => $store->id, 'device_id' => $device->id, 'device_created_at' => now()]);
            DB::table('shift_count_lines')->insert(['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'count_id' => $countId, 'position' => 1, 'currency' => 'USD', 'denomination_minor' => 2000, 'quantity' => 1]);
            DB::table('cash_events')->insert(['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'store_id' => $store->id, 'device_id' => $device->id, 'shift_id' => $shiftId, 'kind' => 'pay_out', 'reason' => 'expense', 'expense_category' => 'transport', 'rate' => '1', 'currency' => 'USD', 'amount_minor' => 500, 'device_created_at' => now()]);
            DB::table('account_payments')->insert(['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'customer_id' => (string) Str::uuid7(), 'store_id' => $store->id, 'device_id' => $device->id, 'shift_id' => $shiftId, 'method' => 'cash', 'currency' => 'USD', 'amount_minor' => 1000, 'rate' => '1', 'account_currency' => 'USD', 'account_minor' => 1000, 'account_rate' => '1', 'occurred_at' => now()]);
        }

        return [$mbare, $avondale];
    });

    $download = fn (string $table): array => inBusiness($business, fn () => collect(syncStreams())
        ->filter(fn (array $s): bool => streamTable($s['query']) === $table)
        ->flatMap(fn (array $s): array => runStream($s['query'], $business->id, $mbare->id))
        ->values()->all());

    expect(array_column($download('shifts'), 'store_id'))->toBe([$mbare->id])
        ->and($download('shift_counts'))->toHaveCount(1)
        ->and($download('shift_count_lines'))->toHaveCount(1)
        ->and(array_column($download('cash_events'), 'store_id'))->toBe([$mbare->id])
        // ADR 0035: a till's own expenses keep their category and rate; the expenses table itself never syncs.
        ->and($download('cash_events')[0])->toMatchArray(['expense_category' => 'transport', 'rate' => '1.000000'])
        ->and($download('expenses'))->toBe([])
        ->and(array_column($download('account_payments'), 'store_id'))->toBe([$mbare->id])
        ->and($download('account_payments')[0])->toHaveKeys(['shift_id', 'method', 'currency', 'amount_minor', 'created_at'])
        ->and($download('business_currencies')[0])->toHaveKeys(['cash_denominations', 'variance_threshold_minor'])
        ->and(collect(syncStreams())->pluck('query')->implode(' '))->not->toContain('shift_results')->not->toContain('shift_flags');
});

/**
 * The columns the account_payments stream sends: what a shift's cash-up
 * needs, never who paid or what it took off their account (ADR 0033, ADR 0034).
 *
 * @return list<string>
 */
function accountPaymentStreamColumns(): array
{
    $query = (string) collect(syncStreams())->first(fn (array $s): bool => streamTable($s['query']) === 'account_payments')['query'];
    preg_match('/SELECT (.+) FROM/', $query, $match);

    return array_map('trim', explode(',', $match[1] ?? ''));
}
