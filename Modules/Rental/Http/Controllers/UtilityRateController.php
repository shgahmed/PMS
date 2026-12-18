<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\UtilityRate;

/** Tariffs: what a unit of electricity / gas / water costs the tenant. */
class UtilityRateController
{
    use ScopesBuildings;

    public function __construct(private readonly MasterDataService $master) {}

    /** Rates the user may manage: their buildings' own ones, plus the all-building ones for owner / GM. */
    private function manageable(Request $request)
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return UtilityRate::query()->where(function ($q) use ($ids, $request) {
            $q->whereIn('building_id', $ids);
            if (Building::seesAll($request->user())) {
                $q->orWhereNull('building_id');
            }
        });
    }

    private function authorizeRate(Request $request, UtilityRate $rate): void
    {
        abort_unless($this->manageable($request)->whereKey($rate->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $rates = $this->manageable($request)->with('building:id,name')
            ->orderBy('type')->orderByRaw('building_id IS NULL')->orderByDesc('effective_from')->get()
            ->map(fn (UtilityRate $r) => [
                ...$r->only(['id', 'building_id', 'type', 'mode', 'rate', 'slabs', 'service_charge', 'min_charge', 'vat_pct', 'is_active']),
                'effective_from' => $r->effective_from->toDateString(),
                'building' => $r->building?->name,
            ]);

        return Inertia::render('Rental/Meters/Rates', [
            'rates' => $rates,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
            'types' => $this->master->codes(MasterItem::TYPE_METER_TYPE),
            'modes' => UtilityRate::MODES,
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        UtilityRate::create($this->validated($request));

        return back()->with('success', 'Tariff saved. It applies to bills from its start date.');
    }

    public function update(Request $request, UtilityRate $rate): RedirectResponse
    {
        $this->authorizeRate($request, $rate);
        $rate->update($this->validated($request));

        return back()->with('success', 'Tariff updated.');
    }

    public function destroy(Request $request, UtilityRate $rate): RedirectResponse
    {
        $this->authorizeRate($request, $rate);
        $rate->delete();

        return back()->with('success', 'Tariff deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['nullable', 'integer'],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_METER_TYPE))],
            'mode' => ['required', Rule::in(UtilityRate::MODES)],
            'rate' => ['nullable', 'required_if:mode,flat', 'numeric', 'min:0', 'max:99999'],
            'slabs' => ['nullable', 'required_if:mode,slab', 'array', 'min:1', 'max:10'],
            'slabs.*.up_to' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'slabs.*.rate' => ['required_with:slabs', 'numeric', 'min:0', 'max:99999'],
            'service_charge' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'min_charge' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'vat_pct' => ['required', 'numeric', 'between:0,100'],
            'effective_from' => ['required', 'date'],
            'is_active' => ['required', 'boolean'],
        ]);

        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } elseif (! Building::seesAll($request->user())) {
            throw ValidationException::withMessages(['building_id' => 'Please choose a building.']);
        }
        $data['building_id'] = $data['building_id'] ?? null;

        if ($data['mode'] === 'slab') {
            $slabs = collect($data['slabs'])->map(fn ($s) => ['up_to' => ($s['up_to'] ?? '') === '' || $s['up_to'] === null ? null : (float) $s['up_to'], 'rate' => (float) $s['rate']]);
            $limits = $slabs->pluck('up_to');
            if ($limits->filter(fn ($v) => $v === null)->count() > 1 || $limits->filter()->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['slabs' => 'Each band needs a different upper limit; only the last band may be open-ended.']);
            }
            $data['slabs'] = $slabs->sortBy(fn ($s) => $s['up_to'] ?? INF)->values()->all();
            $data['rate'] = 0;
        } else {
            $data['slabs'] = null;
        }

        return $data;
    }
}
