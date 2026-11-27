<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\PriceLevel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRD-09: price levels of the current business. Retail and Wholesale come
 * with every business; custom levels may be added. Retail is never
 * archived, because it is the price whenever no other level applies.
 */
final readonly class ManagePriceLevels
{
    public function __construct(private Audit $audit) {}

    /**
     * The built-in levels, for a business being created.
     */
    public function seed(): void
    {
        PriceLevel::query()->create(['key' => PriceLevel::RETAIL, 'name' => __('Retail'), 'position' => 0]);
        PriceLevel::query()->create(['key' => PriceLevel::WHOLESALE, 'name' => __('Wholesale'), 'position' => 1]);
    }

    public function create(string $name): PriceLevel
    {
        $this->ensureFree($name);

        return DB::transaction(function () use ($name): PriceLevel {
            $last = PriceLevel::query()->max('position');
            $level = PriceLevel::query()->create(['name' => $name, 'position' => is_int($last) ? $last + 1 : 0]);
            $this->audit->record('price_level.created', $level, after: ['name' => $name]);

            return $level;
        });
    }

    public function rename(PriceLevel $level, string $name): PriceLevel
    {
        if ($name === $level->name) {
            return $level;
        }

        $this->ensureFree($name, $level->id);

        return DB::transaction(function () use ($level, $name): PriceLevel {
            $before = $level->name;
            $level->forceFill(['name' => $name])->save();
            $this->audit->record('price_level.updated', $level, before: ['name' => $before], after: ['name' => $name]);

            return $level;
        });
    }

    public function archive(PriceLevel $level): PriceLevel
    {
        if ($level->isRetail()) {
            throw ValidationException::withMessages(['level' => __('Retail is the price whenever no other level applies, so it cannot be archived.')]);
        }

        if ($level->archived_at !== null) {
            return $level;
        }

        return DB::transaction(function () use ($level): PriceLevel {
            $level->forceFill(['archived_at' => now()])->save();
            $this->audit->record('price_level.archived', $level, after: ['name' => $level->name]);

            return $level;
        });
    }

    private function ensureFree(string $name, ?string $except = null): void
    {
        $taken = PriceLevel::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('Another price level already has this name.')]);
        }
    }
}
