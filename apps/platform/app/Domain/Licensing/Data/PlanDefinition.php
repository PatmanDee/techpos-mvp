<?php

namespace App\Domain\Licensing\Data;

use App\Domain\Licensing\Module;
use Brick\Money\Money;

/**
 * A plan as an operator sets it (ADR 0016). The price is per shop per
 * month, in USD. A null limit means no limit.
 */
final readonly class PlanDefinition
{
    /**
     * @param  list<Module>  $modules
     */
    public function __construct(
        public string $name,
        public Money $price,
        public array $modules,
        public ?int $maxShops,
        public ?int $maxDevices,
        public ?int $maxStaff,
    ) {}

    /**
     * @return array{name: string, price_minor: int, modules: list<string>, max_shops: int|null, max_devices: int|null, max_staff: int|null}
     */
    public function toColumns(): array
    {
        return [
            'name' => $this->name,
            'price_minor' => $this->price->getMinorAmount()->toInt(),
            'modules' => Module::keys(Module::fromKeys([Module::Core->value, ...Module::keys($this->modules)])),
            'max_shops' => $this->maxShops,
            'max_devices' => $this->maxDevices,
            'max_staff' => $this->maxStaff,
        ];
    }
}
