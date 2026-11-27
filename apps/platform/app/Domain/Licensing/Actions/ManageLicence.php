<?php

namespace App\Domain\Licensing\Actions;

use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\FiscalRule;
use App\Domain\Licensing\LicenceChange;
use App\Domain\Licensing\LicenceState;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Models\ModuleDefinition;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0016: every change to a business's licence. Each writes a new
 * version (the history is append-only), keeps a copy of the prices at the
 * time, checks the Fiscal rule, and is recorded in the operators' audit
 * log. Only operators call these, except start() at onboarding.
 */
final readonly class ManageLicence
{
    public function __construct(
        private TenantContext $tenant,
        private PlatformAudit $audit,
        private Entitlements $entitlements,
    ) {}

    /**
     * The first licence of a business being created. Runs in that business's
     * context (CreateBusiness sets it).
     */
    public function start(Business $business, LicenceTerms $terms, ?User $operator): Licence
    {
        $this->ensureOffered($terms->plan);

        return $this->write($business, $operator, LicenceChange::Started, [
            'plan' => $terms->plan,
            'add_ons' => $terms->addOns,
            'starts_on' => $terms->startsOn,
            'ends_on' => $terms->endsOn,
            'grace_days' => $terms->graceDays,
            'is_trial' => $terms->isTrial,
            'suspended_at' => null,
        ], version: 1);
    }

    public function changePlan(User $operator, Business $business, Plan $plan): Licence
    {
        $this->ensureOffered($plan);

        return $this->change($operator, $business, LicenceChange::PlanChanged, ['plan' => $plan]);
    }

    /**
     * @param  list<Module>  $addOns
     */
    public function setAddOns(User $operator, Business $business, array $addOns): Licence
    {
        return $this->change($operator, $business, LicenceChange::AddOnsChanged, ['add_ons' => $addOns]);
    }

    /**
     * A new end date (and grace days). A renewal ends the trial and lifts a
     * suspension: the client is active again.
     */
    public function renew(User $operator, Business $business, CarbonImmutable $endsOn, int $graceDays, ?string $note = null): Licence
    {
        if ($endsOn < LicenceState::today()) {
            throw ValidationException::withMessages(['ends_on' => __('A renewal ends today or later.')]);
        }

        return $this->change($operator, $business, LicenceChange::Renewed, [
            'ends_on' => $endsOn,
            'grace_days' => $graceDays,
            'is_trial' => false,
            'suspended_at' => null,
        ], $note);
    }

    public function suspend(User $operator, Business $business, ?string $note = null): Licence
    {
        return $this->change($operator, $business, LicenceChange::Suspended, ['suspended_at' => CarbonImmutable::now()], $note);
    }

    /**
     * Lifts a suspension made by an operator. A licence whose grace has run
     * out needs a renewal instead: the dates would suspend it again.
     */
    public function reactivate(User $operator, Business $business, ?string $note = null): Licence
    {
        $state = $this->entitlements->state($business->id);

        if ($state->licence->suspended_at === null) {
            throw ValidationException::withMessages(['licence' => __('This client is not suspended by an operator.')]);
        }

        if ($state->graceEndsOn !== null && LicenceState::today() > $state->graceEndsOn) {
            throw ValidationException::withMessages(['licence' => __('The licence and its grace have ended: renew it instead.')]);
        }

        return $this->change($operator, $business, LicenceChange::Reactivated, ['suspended_at' => null], $note);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function change(User $operator, Business $business, LicenceChange $change, array $changes, ?string $note = null): Licence
    {
        return $this->tenant->runAs($business->id, function () use ($operator, $business, $change, $changes, $note): Licence {
            $current = Licence::current() ?? abort(404);

            return $this->write($business, $operator, $change, [
                'plan' => $current->plan,
                'add_ons' => $current->addOns(),
                'starts_on' => $current->starts_on,
                'ends_on' => $current->ends_on,
                'grace_days' => $current->grace_days,
                'is_trial' => $current->is_trial,
                'suspended_at' => $current->suspended_at,
                ...$changes,
            ], $current->version + 1, $note);
        });
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    private function write(Business $business, ?User $operator, LicenceChange $change, array $terms, int $version, ?string $note = null): Licence
    {
        /** @var Plan $plan */
        $plan = $terms['plan'];
        /** @var list<Module> $requested */
        $requested = $terms['add_ons'];
        /** @var CarbonImmutable $startsOn */
        $startsOn = $terms['starts_on'];
        /** @var CarbonImmutable|null $endsOn */
        $endsOn = $terms['ends_on'];
        /** @var int $graceDays */
        $graceDays = $terms['grace_days'];

        // Add-ons are only the paid extras the plan does not already have.
        $addOns = array_values(array_filter(
            $requested,
            fn (Module $module): bool => $module->isAddOn() && ! in_array($module, $plan->modules(), true),
        ));

        if ($endsOn !== null && $endsOn < $startsOn) {
            throw ValidationException::withMessages(['ends_on' => __('The licence cannot end before it starts.')]);
        }

        if ($graceDays < 0 || $graceDays > 90) {
            throw ValidationException::withMessages(['grace_days' => __('Grace is 0 to 90 days.')]);
        }

        if (! FiscalRule::isMet($business->vat_registered, Module::fromKeys([...Module::keys($plan->modules()), ...Module::keys($addOns)]))) {
            throw ValidationException::withMessages([
                'add_ons' => __('This business is VAT-registered and sells, so its licence must include Fiscal.'),
            ]);
        }

        $prices = ModuleDefinition::query()->whereIn('key', Module::keys($addOns))->pluck('price_minor', 'key');
        $addOnPrices = [];

        foreach ($addOns as $module) {
            $price = $prices->get($module->value);
            $addOnPrices[$module->value] = is_int($price) ? $price : 0;
        }

        try {
            $licence = DB::transaction(function () use ($business, $operator, $change, $terms, $plan, $addOns, $addOnPrices, $startsOn, $endsOn, $graceDays, $version, $note): Licence {
                $licence = Licence::query()->create([
                    'version' => $version,
                    'plan_id' => $plan->id,
                    'add_ons' => Module::keys($addOns),
                    'starts_on' => $startsOn->toDateString(),
                    'ends_on' => $endsOn?->toDateString(),
                    'grace_days' => $graceDays,
                    'is_trial' => $terms['is_trial'],
                    'suspended_at' => $terms['suspended_at'],
                    'plan_price_minor' => $plan->price_minor,
                    'add_on_prices' => $addOnPrices,
                    'currency' => $plan->currency,
                    'change_type' => $change,
                    'note' => $note,
                    'created_by_user_id' => $operator?->id,
                ]);

                $this->audit->record($operator, 'licence.'.$change->value, $business->id, after: [
                    'version' => $version,
                    'plan' => $plan->key,
                    'add_ons' => Module::keys($addOns),
                    'starts_on' => $startsOn->toDateString(),
                    'ends_on' => $endsOn?->toDateString(),
                    'grace_days' => $graceDays,
                    'is_trial' => $terms['is_trial'],
                    'suspended' => $terms['suspended_at'] !== null,
                    'note' => $note,
                ]);

                return $licence;
            });
        } catch (UniqueConstraintViolationException) {
            // Another operator changed this licence at the same moment.
            throw ValidationException::withMessages(['licence' => __('This licence was just changed by someone else. Reload and try again.')]);
        }

        Entitlements::forgetResolved();

        return $licence->setRelation('plan', $plan);
    }

    private function ensureOffered(Plan $plan): void
    {
        if ($plan->archived_at !== null) {
            throw ValidationException::withMessages(['plan_id' => __('This plan is no longer offered.')]);
        }
    }
}
