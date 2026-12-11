<?php

namespace App\Console\Commands;

use App\Domain\Identity\PhoneNumber;
use App\Domain\Platform\PlatformAudit;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Grants or revokes the platform-operator flag (ADR 0015). The only way to
 * set it: no web page can, so a stolen back-office session never makes
 * someone an operator.
 */
class PlatformOperatorCommand extends Command
{
    protected $signature = 'pos:platform-operator
        {phone : The account\'s phone number}
        {--revoke : Remove the flag instead}';

    protected $description = 'Make an account a ZimOrbit operator (or stop it being one)';

    public function handle(PlatformAudit $audit): int
    {
        $phone = (string) $this->argument('phone');
        $user = PhoneNumber::isValid($phone)
            ? User::query()->where('phone', PhoneNumber::parse($phone)->e164)->first()
            : null;

        if ($user === null) {
            $this->error('No account has that phone number.');

            return self::FAILURE;
        }

        $operator = ! $this->option('revoke');
        $user->forceFill(['is_platform_operator' => $operator])->save();

        $audit->record(null, $operator ? 'operator.granted' : 'operator.revoked', subject: $user);

        $this->info($operator
            ? "{$user->name} is now a ZimOrbit operator. They need 2FA to open /admin."
            : "{$user->name} is no longer a ZimOrbit operator.");

        return self::SUCCESS;
    }
}
