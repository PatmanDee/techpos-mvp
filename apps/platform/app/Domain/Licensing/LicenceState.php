<?php

namespace App\Domain\Licensing;

use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Models\Plan;
use Carbon\CarbonImmutable;

/**
 * A licence as it stands at a moment (ADR 0016). Days are counted in
 * Harare: the licence runs to the end of its last day, grace runs for
 * grace_days more days, and the business is suspended from midnight after
 * that, or from the moment an operator suspended it, whichever is first.
 */
final readonly class LicenceState
{
    /**
     * @param  list<Module>  $modules
     */
    private function __construct(
        public Licence $licence,
        public Plan $plan,
        public LicenceStatus $status,
        public array $modules,
        public ?int $daysLeft,
        public ?CarbonImmutable $graceEndsOn,
        public ?int $graceDaysLeft,
        public ?CarbonImmutable $suspendedSince,
    ) {}

    public static function of(Licence $licence, Plan $plan, CarbonImmutable $now): self
    {
        $timezone = self::timezone();
        $today = $now->setTimezone($timezone)->startOfDay();
        $endsOn = $licence->ends_on === null ? null : CarbonImmutable::parse($licence->ends_on->toDateString(), $timezone);
        $graceEndsOn = $endsOn?->addDays($licence->grace_days);

        $suspendedSince = $licence->suspended_at?->setTimezone($timezone);
        $graceOver = $graceEndsOn?->addDay();

        if ($graceOver !== null && $today >= $graceOver && ($suspendedSince === null || $graceOver < $suspendedSince)) {
            $suspendedSince = $graceOver;
        }

        $status = match (true) {
            $suspendedSince !== null => LicenceStatus::Suspended,
            $endsOn !== null && $today > $endsOn => LicenceStatus::Grace,
            $licence->is_trial => LicenceStatus::Trial,
            default => LicenceStatus::Active,
        };

        return new self(
            licence: $licence,
            plan: $plan,
            status: $status,
            modules: Module::fromKeys([...Module::keys($plan->modules()), ...$licence->add_ons]),
            daysLeft: $endsOn === null ? null : self::daysBetween($today, $endsOn),
            graceEndsOn: $graceEndsOn,
            graceDaysLeft: $status === LicenceStatus::Grace && $graceEndsOn !== null ? self::daysBetween($today, $graceEndsOn) : null,
            suspendedSince: $suspendedSince,
        );
    }

    public static function timezone(): string
    {
        $timezone = config('pos.licences.timezone');

        return is_string($timezone) ? $timezone : 'Africa/Harare';
    }

    /**
     * Today in Harare, at midnight.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    public function has(Module $module): bool
    {
        return in_array($module, $this->modules, true);
    }

    public function isSuspended(): bool
    {
        return $this->status === LicenceStatus::Suspended;
    }

    /**
     * Whether a moment falls in the suspension (a sale made then is flagged).
     */
    public function suspendedAt(CarbonImmutable $moment): bool
    {
        return $this->suspendedSince !== null && $moment >= $this->suspendedSince;
    }

    private static function daysBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) round($from->diffInDays($to, false));
    }
}
