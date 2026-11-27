<?php

namespace App\Domain\Licensing\Data;

use App\Domain\Licensing\LicenceState;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use Carbon\CarbonImmutable;

/**
 * The licence a business starts with (ADR 0016): chosen by the operator
 * when adding a client, or the default trial for onboarding.
 */
final readonly class LicenceTerms
{
    /**
     * @param  list<Module>  $addOns
     */
    public function __construct(
        public Plan $plan,
        public array $addOns,
        public CarbonImmutable $startsOn,
        public ?CarbonImmutable $endsOn,
        public int $graceDays,
        public bool $isTrial,
    ) {}

    /**
     * The default trial on a plan, from today in Harare. A VAT-registered
     * business that sells gets Fiscal with it, because it must fiscalise.
     */
    public static function trial(?Plan $plan = null, bool $vatRegistered = false): self
    {
        $plan ??= self::defaultPlan();
        $today = LicenceState::today();
        $addOns = $vatRegistered && in_array(Module::Selling, $plan->modules(), true) ? [Module::Fiscal] : [];

        return new self(
            plan: $plan,
            addOns: $addOns,
            startsOn: $today,
            endsOn: $today->addDays(self::config('trial_days', 30)),
            graceDays: self::config('grace_days', 7),
            isTrial: true,
        );
    }

    public static function defaultPlan(): Plan
    {
        $key = config('pos.licences.default_plan');

        return Plan::query()->where('key', is_string($key) ? $key : 'shop')->firstOrFail();
    }

    public static function config(string $key, int $default): int
    {
        $value = config('pos.licences.'.$key);

        return is_int($value) ? $value : $default;
    }
}
