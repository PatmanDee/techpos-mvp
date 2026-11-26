<?php

namespace App\Providers;

use App\Domain\Devices\DeviceAccessToken;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use App\Domain\Messaging\LogOneTimeCodeSender;
use App\Domain\Messaging\UnconfiguredOneTimeCodeSender;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
