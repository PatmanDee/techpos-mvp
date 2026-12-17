<?php

namespace App\Providers;

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Devices\DeviceAccessToken;
use App\Domain\Devices\Models\Device;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Licensing\Entitlements;
use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use App\Domain\Messaging\LogOneTimeCodeSender;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Messaging\UnconfiguredOneTimeCodeSender;
use App\Domain\Messaging\WaLinkMessageSender;
use App\Domain\Payments\Models\PaymentCheck;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Profit\ProfitReport;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Sync\Actions\ProcessUpload;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\Models\WalletEntry;
use App\Policies\AccountEntryPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\BusinessCurrencyPolicy;
use App\Policies\BusinessMessagePolicy;
use App\Policies\BusinessPolicy;
use App\Policies\CataloguePolicy;
use App\Policies\CounterPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\DevicePolicy;
use App\Policies\ExchangeRatePolicy;
use App\Policies\ExpensePolicy;
use App\Policies\MembershipPolicy;
use App\Policies\PaymentCheckPolicy;
use App\Policies\PaymentMethodPolicy;
use App\Policies\ProfitPolicy;
use App\Policies\RolePolicy;
use App\Policies\ShiftPolicy;
use App\Policies\StockPolicy;
use App\Policies\StorePolicy;
use App\Policies\SupplierPolicy;
use App\Policies\WalletEntryPolicy;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One tenant context per request or job (ADR 0003).
        $this->app->scoped(TenantContext::class);

        $this->app->singleton(PinHasher::class, function (): PinHasher {
            $pepper = config('pos.pins.pepper');

            if (! is_string($pepper) || $pepper === '') {
                if ($this->app->isProduction()) {
                    throw new RuntimeException('POS_PIN_PEPPER must be set in production.');
                }

                $pepper = hash_hmac('sha256', 'pin-lookup-pepper', config()->string('app.key'));
            }

            return new PinHasher(config()->integer('pos.pins.iterations'), $pepper);
        });

        // Until a WhatsApp/SMS provider is chosen: log locally, refuse in production.
        $this->app->bind(SendsOneTimeCodes::class, fn () => $this->app->isProduction()
            ? new UnconfiguredOneTimeCodeSender
            : new LogOneTimeCodeSender);

        // NOT-01, ADR 0032 part 9: until a WhatsApp provider is chosen,
        // messages are handed to the business's own WhatsApp as wa.me links.
        $this->app->bind(SendsBusinessMessages::class, WaLinkMessageSender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // A long-running worker reuses its database connection: clear the
        // previous job's business before each job, so it can never leak.
        Queue::before(fn () => app(TenantContext::class)->forget());

        // Device tokens carry their business (ADR 0003).
        Sanctum::usePersonalAccessTokenModel(DeviceAccessToken::class);

        $this->configureDeviceRateLimits();

        $this->configureApiDocs();

        $this->configurePolicies();

        // One Pennant feature per module, scoped to the business (ADR 0016).
        Entitlements::defineFeatures();
    }

    /**
     * Back-office policies (ADR 0014). Registered by hand because the
     * models live under app/Domain, where Laravel does not look.
     */
    private function configurePolicies(): void
    {
        Gate::policy(Business::class, BusinessPolicy::class);
        Gate::policy(Store::class, StorePolicy::class);
        Gate::policy(Counter::class, CounterPolicy::class);
        Gate::policy(BusinessCurrency::class, BusinessCurrencyPolicy::class);
        Gate::policy(Membership::class, MembershipPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Device::class, DevicePolicy::class);
        Gate::policy(Product::class, CataloguePolicy::class);
        Gate::policy(Category::class, CataloguePolicy::class);
        Gate::policy(PriceLevel::class, CataloguePolicy::class);
        Gate::policy(ExchangeRate::class, ExchangeRatePolicy::class);
        Gate::policy(PaymentMethod::class, PaymentMethodPolicy::class);
        Gate::policy(PaymentCheck::class, PaymentCheckPolicy::class);
        Gate::policy(AuditLogEntry::class, AuditLogPolicy::class);
        Gate::policy(StockLevel::class, StockPolicy::class);
        Gate::policy(StockAdjustment::class, StockPolicy::class);
        Gate::policy(GoodsReceipt::class, StockPolicy::class);
        Gate::policy(PurchaseOrder::class, StockPolicy::class);
        Gate::policy(StockCount::class, StockPolicy::class);
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(CustomerGroup::class, CustomerPolicy::class);
        Gate::policy(WalletEntry::class, WalletEntryPolicy::class);
        Gate::policy(AccountEntry::class, AccountEntryPolicy::class);
        Gate::policy(BusinessMessage::class, BusinessMessagePolicy::class);
        Gate::policy(Shift::class, ShiftPolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);
        Gate::policy(ProfitReport::class, ProfitPolicy::class);
    }

    /**
     * Per-device limits for sync (ADR 0012). A device is not a user, so the
     * limit is keyed on the device id rather than Laravel's user default.
     */
    /**
     * Spec 9.1: Scramble documents the upload from ProcessUpload's signature
     * (it returns an UploadResult) instead of walking everything an upload
     * can do, which took the OpenAPI export past 1 GB once shifts and till
     * account payments joined the upload (ADR 0034).
     */
    private function configureApiDocs(): void
    {
        Scramble::infer()->configure()->buildDefinitionsUsingReflectionFor([ProcessUpload::class]);
    }

    private function configureDeviceRateLimits(): void
    {
        $byDevice = function (Request $request): string {
            $device = Auth::guard('sanctum')->user();

            return $device instanceof Device ? 'device|'.$device->id : 'ip|'.$request->ip();
        };

        RateLimiter::for('sync-upload', fn (Request $request) => Limit::perMinute(120)->by($byDevice($request)));
        RateLimiter::for('sync-token', fn (Request $request) => Limit::perMinute(30)->by($byDevice($request)));
        // A new till fetches every tile thumbnail once (ADR 0025 slice 7).
        RateLimiter::for('catalogue-images', fn (Request $request) => Limit::perMinute(600)->by($byDevice($request)));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
