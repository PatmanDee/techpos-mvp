<?php

namespace App\Http\Controllers\Business;

use App\Domain\Tenancy\Actions\ManageCounters;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\CounterRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * DEV-04: counters, managed on the shops page.
 */
class CounterController extends Controller
{
    public function store(CounterRequest $request, Store $store, ManageCounters $counters): RedirectResponse
    {
        $counters->add($store, $request->counterName());

        return $this->done(__('Counter added.'));
    }

    public function update(CounterRequest $request, Counter $counter, ManageCounters $counters): RedirectResponse
    {
        $counters->rename($counter, $request->counterName());

        return $this->done(__('Counter saved.'));
    }

    public function archive(Counter $counter, ManageCounters $counters): RedirectResponse
    {
        Gate::authorize('archive', $counter);

        $counters->archive($counter);

        return $this->done(__('Counter archived.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.shops.index');
    }
}
