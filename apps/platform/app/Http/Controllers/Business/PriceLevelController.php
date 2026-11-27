<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\ManagePriceLevels;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\CatalogueNameRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRD-09, ADR 0017: Retail, Wholesale and custom price levels.
 */
class PriceLevelController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', PriceLevel::class);

        return Inertia::render('business/price-levels', [
            'levels' => array_values(PriceLevel::query()
                ->orderByRaw('archived_at is not null')
                ->orderBy('position')
                ->get()
                ->map(fn (PriceLevel $level): array => [
                    'id' => $level->id,
                    'key' => $level->key,
                    'name' => $level->name,
                    'archived' => $level->archived_at !== null,
                ])->all()),
        ]);
    }

    public function store(CatalogueNameRequest $request, ManagePriceLevels $levels): RedirectResponse
    {
        $levels->create($request->name());

        return $this->done(__('Price level added.'));
    }

    public function update(CatalogueNameRequest $request, PriceLevel $priceLevel, ManagePriceLevels $levels): RedirectResponse
    {
        $levels->rename($priceLevel, $request->name());

        return $this->done(__('Price level saved.'));
    }

    public function archive(PriceLevel $priceLevel, ManagePriceLevels $levels): RedirectResponse
    {
        Gate::authorize('archive', PriceLevel::class);

        $levels->archive($priceLevel);

        return $this->done(__('Price level archived.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.price-levels.index');
    }
}
