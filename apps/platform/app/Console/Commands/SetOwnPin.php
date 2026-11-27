<?php

namespace App\Console\Commands;

use App\Domain\Identity\Actions\SetPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * A person sets their own PIN in one of their businesses (EMP-03, ADR 0013),
 * through the same SetPin action, rules and audit as the back office will
 * use. A stop-gap until the employee pages exist.
 */
class SetOwnPin extends Command
{
    protected $signature = 'pos:set-pin
        {phone : The person\'s phone number}
        {--business= : Business id, if the person belongs to more than one}
        {--pin= : The PIN; asked for (hidden) when left out}';

    protected $description = 'Set your own 4-digit PIN for a business (until the back office can)';

    public function handle(TenantContext $tenant, SetPin $setPin): int
    {
        $phone = (string) $this->argument('phone');
        $user = PhoneNumber::isValid($phone)
            ? User::query()->where('phone', PhoneNumber::parse($phone)->e164)->first()
            : null;

        if ($user === null) {
            $this->error("No account has the number {$phone}.");

            return self::FAILURE;
        }

        $tenant->setUser($user->id);

        try {
            $businessId = $this->businessId($user);

            if ($businessId === null) {
                return self::FAILURE;
            }

            $pin = $this->option('pin');

            if (! is_string($pin) || $pin === '') {
                $typed = $this->secret('New 4-digit PIN');
                $pin = is_string($typed) ? $typed : '';
            }

            $tenant->runAs($businessId, function () use ($user, $pin, $setPin): void {
                $membership = Membership::query()->with('role')->where('user_id', $user->id)->firstOrFail();
                $setPin->handle($membership, $membership, $pin);
            });
        } catch (ValidationException $e) {
            $this->error($e->validator->errors()->first());

            return self::FAILURE;
        } catch (AuthorizationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $tenant->forget();
        }

        $this->info('PIN set. It reaches registered devices on their next sync.');

        return self::SUCCESS;
    }

    private function businessId(User $user): ?string
    {
        $chosen = $this->option('business');
        $businessIds = Membership::ownedByUserAcrossBusinesses($user)
            ->whereNull('deactivated_at')
            ->pluck('business_id')
            ->filter(fn (mixed $id): bool => is_string($id))
            ->values()
            ->all();

        if (is_string($chosen) && $chosen !== '') {
            if (! in_array($chosen, $businessIds, true)) {
                $this->error('This person is not an active member of that business.');

                return null;
            }

            return $chosen;
        }

        if (count($businessIds) !== 1) {
            $this->error(count($businessIds) === 0
                ? 'This person has no business yet.'
                : 'This person belongs to several businesses: pass --business=<id>.');

            return null;
        }

        return $businessIds[0];
    }
}
