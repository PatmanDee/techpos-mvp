<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRD-01: product categories of the current business. Names are unique
 * whatever the case. Archived, never deleted; products keep theirs.
 */
final readonly class ManageCategories
{
    public function __construct(private Audit $audit) {}

    public function create(string $name): Category
    {
        $this->ensureFree($name);

        return DB::transaction(function () use ($name): Category {
            $category = Category::query()->create(['name' => $name]);
            $this->audit->record('category.created', $category, after: ['name' => $name]);

            return $category;
        });
    }

    public function rename(Category $category, string $name): Category
    {
        if ($name === $category->name) {
            return $category;
        }

        $this->ensureFree($name, $category->id);

        return DB::transaction(function () use ($category, $name): Category {
            $before = $category->name;
            $category->forceFill(['name' => $name])->save();
            $this->audit->record('category.updated', $category, before: ['name' => $before], after: ['name' => $name]);

            return $category;
        });
    }

    public function archive(Category $category): Category
    {
        if ($category->archived_at !== null) {
            return $category;
        }

        return DB::transaction(function () use ($category): Category {
            $category->forceFill(['archived_at' => now()])->save();
            $this->audit->record('category.archived', $category, after: ['name' => $category->name]);

            return $category;
        });
    }

    private function ensureFree(string $name, ?string $except = null): void
    {
        $taken = Category::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('Another category already has this name.')]);
        }
    }
}
