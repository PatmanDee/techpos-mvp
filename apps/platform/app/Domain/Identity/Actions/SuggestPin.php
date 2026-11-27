<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Identity\Pins\PinRules;
use App\Domain\Tenancy\TenantContext;
use Closure;
use RuntimeException;

/**
 * EMP-03: a random PIN to offer when setting one. It follows the PIN rules
 * and nobody in the current business uses it, which only the server can
 * know (PINs are stored as keyed lookups, ADR 0010). Offering it saves
 * nothing; SetPin checks it again when it is saved.
 */
final readonly class SuggestPin
{
    /** @var Closure(): string */
    private Closure $random;

    /**
     * @param  (Closure(): string)|null  $random  Draws a 4-digit candidate; replaceable in tests.
     */
    public function __construct(
        private PinHasher $hasher,
        private TenantContext $tenant,
        ?Closure $random = null,
    ) {
        $this->random = $random ?? fn (): string => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    public function handle(): string
    {
        $businessId = $this->tenant->requireBusinessId();

        // 10,000 PINs, a few dozen blocked and a shop's staff using some:
        // a free one turns up within a handful of draws.
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $pin = ($this->random)();

            if (PinRules::problemWith($pin) !== null) {
                continue;
            }

            if (! Membership::query()->where('pin_lookup', $this->hasher->lookup($businessId, $pin))->exists()) {
                return $pin;
            }
        }

        throw new RuntimeException('No free PIN found.');
    }
}
