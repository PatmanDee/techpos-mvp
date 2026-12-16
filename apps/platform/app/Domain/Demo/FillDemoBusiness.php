<?php

namespace App\Domain\Demo;

use App\Domain\Catalogue\Actions\ManageCategories;
use App\Domain\Catalogue\Actions\SaveProduct;
use App\Domain\Catalogue\Data\PackData;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Data\VariantData;
use App\Domain\Catalogue\Data\VariantStock;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Unit;
use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Credit\CreditTerms;
use App\Domain\Currency\Actions\SetExchangeRate;
use App\Domain\Currency\CurrentRates;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Devices\Models\Device;
use App\Domain\Expenses\Actions\RecordExpense;
use App\Domain\Expenses\Actions\ReverseExpense;
use App\Domain\Expenses\Data\NewExpense;
use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\WaLinkMessageSender;
use App\Domain\Payments\Actions\ManagePaymentMethods;
use App\Domain\Payments\Actions\SetFeeRule;
use App\Domain\Payments\Data\PaymentMethodSettings;
use App\Domain\Payments\PaymentRules;
use App\Domain\Purchasing\Actions\ManageSuppliers;
use App\Domain\Purchasing\Actions\ReceiveStock;
use App\Domain\Purchasing\Data\ReceiptData;
use App\Domain\Purchasing\Data\ReceiptLineData;
use App\Domain\Purchasing\Data\SupplierData;
use App\Domain\Sales\Models\Sale;
use App\Domain\Stock\Actions\AdjustStock;
use App\Domain\Stock\Actions\RunStockCount;
use App\Domain\Stock\AdjustmentMode;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\CountKind;
use App\Domain\Stock\Data\AdjustmentData;
use App\Domain\Stock\Data\AdjustmentLineData;
use App\Domain\Stock\Data\CountData;
use App\Domain\Stock\Data\CountEntryData;
use App\Domain\Sync\Actions\ProcessUpload;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Features\TillCredit;
use App\Features\TillCustomers;
use App\Features\TillExpenses;
use App\Features\TillShifts;
use App\Features\TillWallet;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use UnexpectedValueException;

/**
 * Fills an empty business with fourteen days of made-up trade, for testing
 * by hand (SETUP.md). Everything goes through the same Actions as the back
 * office and the same upload path as a till, so costs, stock, audit entries
 * and flags are real and no ledger row is written by hand.
 *
 * The past is written by setting the app's clock to each demo day, which is
 * why it runs only where the environment is local or testing. All of it is
 * one transaction: a run that stops leaves nothing.
 */
final readonly class FillDemoBusiness
{
    private const string FILE = 'demo/hardware-grocery.json';

    /** Before the first demo day: settings, products and goods received. */
    private const int SETUP_DAY = -16;

    public function __construct(
        private Application $app,
        private TenantContext $tenant,
        private SendsBusinessMessages $sender,
        private CurrentRates $rates,
        private PaymentRules $paymentRules,
        private ManagePaymentMethods $methods,
        private SetFeeRule $fees,
        private SetExchangeRate $setRate,
        private ManageCategories $categories,
        private SaveProduct $products,
        private ManageSuppliers $suppliers,
        private ReceiveStock $receive,
        private AdjustStock $adjust,
        private ManageCustomers $customers,
        private UpdateCreditSettings $credit,
        private ProcessUpload $upload,
        private RunStockCount $counts,
        private RecordExpense $expenses,
        private ReverseExpense $reverseExpense,
    ) {}

    /**
     * @return bool False when the business was already filled; nothing is added.
     *
     * @throws DemoRefused
     */
    public function handle(string $businessId, string $tillCode): bool
    {
        if (! $this->app->environment('local', 'testing')) {
            throw DemoRefused::because('environment');
        }

        // This one only builds a WhatsApp link for a person to press.
        if (! $this->sender instanceof WaLinkMessageSender) {
            throw DemoRefused::because('messages');
        }

        if (! Str::isUuid($businessId)) {
            throw DemoRefused::because('unknown_business');
        }

        $clock = CarbonImmutable::getTestNow();
        $user = $this->tenant->userId();

        try {
            return $this->tenant->runAs($businessId, fn (): bool => DB::transaction(fn (): bool => $this->fill($businessId, $tillCode)));
        } finally {
            CarbonImmutable::setTestNow($clock);
            $this->tenant->setUser($user);
        }
    }

    private function fill(string $businessId, string $tillCode): bool
    {
        // Locked, so two runs at once cannot both fill it.
        $business = Business::query()->lockForUpdate()->find($businessId) ?? throw DemoRefused::because('unknown_business');
        $mine = SyncUploadItem::query()->where('idempotency_key', 'like', DemoTill::KEY_PREFIX.'%');

        if (Sale::query()->whereNotIn('id', (clone $mine)->where('table_name', 'sales')->selectRaw('row_id::uuid'))->exists()) {
            throw DemoRefused::because('other_sales');
        }

        if ((clone $mine)->exists()) {
            return false;
        }

        $shop = $this->shop($business, $tillCode);
        $data = DemoRow::file(database_path(self::FILE));
        $this->tenant->setUser($shop->owner->user_id);

        $this->settings($shop, $data);
        $this->catalogue($shop, $data);
        $this->stock($shop, $data);
        $this->people($shop, $data);

        $till = new DemoTill($shop, $this->rates, $this->paymentRules);

        foreach ($data->rows('days') as $day) {
            $this->trade($shop, $data, $till, $day);
        }

        return true;
    }

    /**
     * Who and what the data needs. The expected figures count on no VAT.
     */
    private function shop(Business $business, string $tillCode): DemoShop
    {
        if (Product::query()->exists()) {
            throw DemoRefused::because('has_products');
        }

        if ($business->vat_registered || $business->base_currency !== 'USD' || array_diff(['ZWG', 'ZAR'], $this->rates->currencies()) !== []) {
            throw DemoRefused::because('settings');
        }

        $till = Device::query()->where('code', $tillCode)->get()->first(fn (Device $device): bool => $device->isActive())
            ?? throw DemoRefused::because('no_till', ['till' => $tillCode]);

        return new DemoShop($business, $till, $this->person(SystemRole::Owner), $this->person(SystemRole::Cashier));
    }

    private function person(SystemRole $role): Membership
    {
        return Membership::query()->with('role')->whereNull('deactivated_at')->orderBy('id')->get()
            ->first(fn (Membership $person): bool => $person->role->key === $role)
            ?? throw DemoRefused::because('no_person', ['role' => $role->label()]);
    }

    private function settings(DemoShop $shop, DemoRow $data): void
    {
        self::clock($shop->at(self::SETUP_DAY, '07:00'));

        foreach ([TillCustomers::class, TillWallet::class, TillCredit::class, TillShifts::class, TillExpenses::class] as $feature) {
            Feature::for($shop->business)->activate($feature);
        }

        foreach (['ecocash', 'account', 'store_credit'] as $key) {
            $method = $shop->method($key);
            $this->methods->update($method, new PaymentMethodSettings(null, true, $method->currencies, $method->needs_reference));
        }

        foreach ($data->rows('fees') as $fee) {
            $this->fees->handle($shop->method($fee->text('method')), BigDecimal::of($fee->text('percent')), Money::zero($fee->text('currency')), false, null);
        }

        $this->newRates($shop, $data, self::SETUP_DAY);
    }

    private function newRates(DemoShop $shop, DemoRow $data, int $day): void
    {
        foreach ($data->rows('rates') as $rate) {
            if ($rate->int('day') === $day) {
                self::clock($shop->at($day, $rate->text('time')));
                $this->setRate->handle($shop->business, $rate->text('currency'), null, BigDecimal::of($rate->text('rate')), null, confirmed: true);
            }
        }
    }

    private function catalogue(DemoShop $shop, DemoRow $data): void
    {
        self::clock($shop->at(self::SETUP_DAY, '08:00'));
        $retail = $shop->level('retail')->id;
        $wholesale = $shop->level('wholesale')->id;
        $categories = [];

        foreach ($data->texts('categories') as $name) {
            $categories[$name] = $this->categories->create($name)->id;
        }

        foreach ($data->rows('products') as $row) {
            $this->products->handle(null, new ProductData(
                name: $row->text('name'),
                categoryId: $categories[$row->text('category')] ?? throw new UnexpectedValueException('Unknown demo category.'),
                description: null,
                taxCategory: TaxCategory::Standard,
                availableForSale: true,
                variants: array_map(fn (DemoRow $variant): VariantData => self::variant($variant, $retail, $wholesale), $row->rows('variants')),
            ), mayChangeCosts: true);

            foreach ($row->rows('variants') as $variant) {
                $sku = $variant->text('sku');
                $shop->items[$sku] = $variant;
                $shop->variants[$sku] = ProductVariant::query()->where('sku', $sku)->firstOrFail();
                $shop->names[$sku] = trim($row->text('name').' '.$variant->textOrNull('variant'));
            }
        }
    }

    /**
     * Without a cost: receiving goods sets it, as in a real shop.
     */
    private static function variant(DemoRow $variant, string $retail, string $wholesale): VariantData
    {
        $zwg = $variant->intOrNull('retail_zwg');

        return new VariantData(
            id: null,
            name: $variant->textOrNull('variant'),
            sku: $variant->text('sku'),
            barcodes: [$variant->text('barcode')],
            cost: null,
            prices: [
                $retail => ['USD' => Money::ofMinor($variant->int('retail_usd'), 'USD')] + ($zwg === null ? [] : ['ZWG' => Money::ofMinor($zwg, 'ZWG')]),
                $wholesale => ['USD' => Money::ofMinor($variant->int('wholesale_usd'), 'USD')],
            ],
            unit: Unit::from($variant->text('unit')),
            packs: self::packs($variant->rowOrNull('pack'), $retail, $wholesale),
            stock: new VariantStock(track: true, lowStockAt: (string) $variant->int('low_stock_at')),
        );
    }

    /**
     * @return list<PackData>
     */
    private static function packs(?DemoRow $pack, string $retail, string $wholesale): array
    {
        if ($pack === null) {
            return [];
        }

        return [new PackData(
            id: null,
            name: $pack->text('name'),
            factor: $pack->text('factor'),
            sold: $pack->flag('sold'),
            bought: $pack->flag('bought'),
            barcodes: [$pack->text('barcode')],
            prices: $pack->flag('sold') ? [
                $retail => ['USD' => Money::ofMinor($pack->int('retail'), 'USD')],
                $wholesale => ['USD' => Money::ofMinor($pack->int('wholesale'), 'USD')],
            ] : [],
        )];
    }

    /**
     * Suppliers, goods received, and opening stock for the items left
     * without a cost on purpose.
     */
    private function stock(DemoShop $shop, DemoRow $data): void
    {
        self::clock($shop->at(self::SETUP_DAY, '09:00'));
        $suppliers = [];

        foreach ($data->rows('suppliers') as $row) {
            $suppliers[$row->text('key')] = $this->suppliers->create(new SupplierData(name: $row->text('name'), currency: $row->text('currency')))->id;
        }

        foreach ($data->rows('receipts') as $row) {
            $at = $shop->at($row->int('day'), $row->text('time'));
            self::clock($at);
            $this->receive->handle(new ReceiptData(
                id: (string) Str::uuid7(),
                storeId: $shop->till->store_id,
                supplierId: $suppliers[$row->text('supplier')],
                supplierInvoice: $row->text('invoice'),
                invoiceDate: $at->toDateString(),
                currency: $row->text('currency'),
                rate: $row->textOrNull('rate'),
                note: null,
                lines: array_map(fn (DemoRow $line): ReceiptLineData => new ReceiptLineData(
                    variantId: $shop->variant($line->text(0))->id,
                    packId: $shop->pack($line->text(0), $line->textOrNull(1))?->id,
                    quantity: $line->text(2),
                    unitCost: (string) Money::ofMinor($line->int(3), $row->text('currency'))->getAmount(),
                ), $row->rows('lines')),
            ), $shop->owner);
        }

        $opening = $data->row('opening');
        self::clock($shop->at($opening->int('day'), $opening->text('time')));
        $this->adjust->handle(new AdjustmentData(
            id: (string) Str::uuid7(),
            storeId: $shop->till->store_id,
            reason: AdjustmentReason::Opening,
            note: null,
            lines: array_map(
                fn (DemoRow $line): AdjustmentLineData => new AdjustmentLineData($shop->variant($line->text(0))->id, AdjustmentMode::Add, $line->text(1)),
                $opening->rows('lines'),
            ),
        ), $shop->owner);
    }

    private function people(DemoShop $shop, DemoRow $data): void
    {
        self::clock($shop->at(self::SETUP_DAY + 1, '17:00'));

        foreach ($data->rows('customers') as $row) {
            $level = $row->textOrNull('level');
            $credit = $row->rowOrNull('credit');
            // No consent to messages: nothing is ever sent to these numbers.
            $customer = $this->customers->create(new CustomerData(
                name: $row->text('name'),
                phone: $row->text('phone'),
                priceLevelId: $level === null ? null : $shop->level($level)->id,
            ), messages: false, membershipId: $shop->owner->id);

            if ($credit !== null) {
                $this->credit->handle($customer, new CreditTerms(Money::ofMinor($credit->int('limit_usd'), 'USD'), $credit->int('days')), $shop->owner->id);
            }

            $shop->customers[$row->text('key')] = $customer;
        }
    }

    /**
     * One day: new rates, the till's upload after it closed, then the office.
     */
    private function trade(DemoShop $shop, DemoRow $data, DemoTill $till, DemoRow $day): void
    {
        $number = $day->int('day');
        $damage = $data->row('damage');
        $count = $data->row('count');

        $this->newRates($shop, $data, $number);
        $items = $till->day($day, $damage->int('day') === $number ? $damage : null);
        self::clock($shop->at($number, $day->text('close'))->addMinutes(5));

        // A till's upload has no signed-in person (ADR 0012).
        $this->tenant->setUser(null);
        $this->upload->handle($shop->till, $items);
        $this->tenant->setUser($shop->owner->user_id);

        $refused = SyncUploadItem::query()->where('device_id', $shop->till->id)->where('status', SyncUploadItem::REFUSED)->first();

        if ($refused !== null) {
            throw new UnexpectedValueException("The server refused a demo {$refused->table_name} row: {$refused->reason}.");
        }

        if ($count->int('day') === $number) {
            $this->count($shop, $count);
        }

        $this->officeExpenses($shop, $data, $number);
    }

    private function count(DemoShop $shop, DemoRow $row): void
    {
        $at = $shop->at($row->int('day'), $row->text('time'));
        self::clock($at);
        $count = $this->counts->create(new CountData(
            id: (string) Str::uuid7(),
            storeId: $shop->till->store_id,
            kind: CountKind::Partial,
            categoryIds: [Category::query()->where('name', $row->text('category'))->firstOrFail()->id],
            supplierIds: [],
            variantIds: [],
            size: 0,
            blind: false,
            recountOverQuantity: null,
            recountOverValueMinor: null,
            note: $row->text('note'),
        ), $shop->owner);
        $count = $this->counts->start($count, $shop->owner);

        foreach ($row->rows('lines') as $i => $line) {
            self::clock($at->addMinutes($i + 1));
            $this->counts->record($count, new CountEntryData((string) Str::uuid7(), $shop->variant($line->text(0))->id, $line->text(1)), $shop->owner);
        }

        self::clock($at->addMinutes(20));
        $this->counts->post($this->counts->finish($count, $shop->owner), $shop->owner, $shop->business->base_currency);
    }

    private function officeExpenses(DemoShop $shop, DemoRow $data, int $day): void
    {
        foreach ($data->rows('expenses') as $row) {
            if ($row->int('day') !== $day) {
                continue;
            }

            self::clock($shop->at($day, '19:00'));
            $expense = $this->expenses->handle(new NewExpense(
                key: (string) Str::uuid7(),
                storeId: $row->flag('shop') ? $shop->till->store_id : null,
                category: ExpenseCategory::from($row->text('category')),
                amount: Money::ofMinor($row->int('amount'), $row->text('currency')),
                method: $row->text('method'),
                paymentMethodId: $shop->method($row->text('method'))->id,
                spentOn: $shop->at($day, '00:00'),
                note: $row->text('note'),
                // The office said "save it anyway" to the duplicate warning.
                confirmed: $row->flag('duplicate'),
            ), $shop->owner->id) ?? throw new UnexpectedValueException('A demo expense was not saved.');

            $reversed = $row->textOrNull('reversed');

            if ($reversed !== null) {
                self::clock($shop->at($day, '19:10'));
                $this->reverseExpense->handle($expense, $reversed, $shop->owner->id);
            }
        }
    }

    private static function clock(CarbonImmutable $at): void
    {
        CarbonImmutable::setTestNow($at->utc());
    }
}
