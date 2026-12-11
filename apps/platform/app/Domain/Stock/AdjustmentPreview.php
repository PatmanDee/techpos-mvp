<?php

namespace App\Domain\Stock;

/**
 * What an adjustment would do (ADR 0027), for the review before saving:
 * each line's level now, the change and the level after, and values in the
 * base currency. Values are null when unknown, and are left out for people
 * who may not see costs.
 */
final readonly class AdjustmentPreview
{
    /**
     * @param  list<array{variant_id: string, name: string, sku: string, unit: string, now: string, change: string, after: string, value: string|null}>  $lines
     */
    public function __construct(
        public array $lines,
        public ?string $value,
        public int $uncosted,
        public string $currency,
    ) {}

    /**
     * @return array{lines: list<array{variant_id: string, name: string, sku: string, unit: string, now: string, change: string, after: string, value: string|null}>, value: string|null, uncosted: int, currency: string}
     */
    public function toArray(bool $withValues): array
    {
        return [
            'lines' => array_map(fn (array $line): array => [...$line, 'value' => $withValues ? $line['value'] : null], $this->lines),
            'value' => $withValues ? $this->value : null,
            'uncosted' => $this->uncosted,
            'currency' => $this->currency,
        ];
    }
}
