<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Platform\FirstPassword;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0015: an operator adds a client after a demo. Creates the owner (the
 * operator vouches for the phone; a first password to change at first
 * sign-in) and the business through the same CreateBusiness as onboarding,
 * with the licence the operator chose (ADR 0016).
 */
final readonly class CreateClient
{
    public function __construct(
        private CreateBusiness $createBusiness,
        private PlatformAudit $audit,
        private TenantContext $tenant,
    ) {}

    /**
     * @return array{business: Business, owner: User, first_password: string}
     */
    public function handle(User $operator, string $ownerName, string $ownerPhone, NewBusiness $business, ?LicenceTerms $licence = null): array
    {
        if (User::query()->where('phone', $ownerPhone)->exists()) {
            throw ValidationException::withMessages([
                'owner_phone' => __('This number already has a ZimOrbit account.'),
            ]);
        }

        $result = DB::transaction(function () use ($operator, $ownerName, $ownerPhone, $business, $licence): array {
            $owner = User::query()->forceCreate([
                'name' => $ownerName,
                'phone' => $ownerPhone,
                'phone_verified_at' => now(),
            ]);
            $password = FirstPassword::issueTo($owner);

            $created = $this->createBusiness->handle($owner, $business, $licence, $operator);

            $this->audit->record($operator, 'client.created', $created->id, $owner, [
                'business' => $created->name,
                'owner_phone' => $ownerPhone,
            ]);

            return ['business' => $created, 'owner' => $owner, 'first_password' => $password];
        });

        // CreateBusiness leaves its business as the current one; the operator
        // goes back to reading across businesses.
        $this->tenant->forget();
        $this->tenant->setUser($operator->id);
        $this->tenant->setPlatformOperator(true);

        return $result;
    }
}
