<?php

namespace App\Domain\Devices\Data;

/**
 * What the POS app sends when the owner (or a manager) signs it in once.
 */
final readonly class DeviceRegistration
{
    public function __construct(
        public string $phone,
        public string $password,
        public string $code,
        public string $businessId,
        public string $storeId,
        public ?string $counterId,
        public string $name,
        public string $platform,
        public string $appVersion,
    ) {}
}
