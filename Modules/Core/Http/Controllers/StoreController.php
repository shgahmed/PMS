<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Store;

/** Stock rooms: normally one per building, plus head-office stores. */
class StoreController
{
    use ScopesBuildings;

    public function index(Request $request): Response
    {
        $values = StockBalance::query()->selectRaw('store_id, SUM(qty * avg_cost) as v, COUNT(CASE WHEN qty > 0 THEN 1 END) as n')->groupBy('store_id')->get()->keyBy('store_id');

        return Inertia::render('Core/Inventory/Stores', [
            'stores' => Store::query()->visibleTo($request->user())->with(['building:id,name', 'keeper:id,name'])->orderBy('name')->get()
                ->map(fn (Store $s) => $s->only(['id', 'name', 'building_id', 'keeper_id', 'is_active', 'notes']) + [
                    'building' => $s->building?->name,
                    'keeper' => $s->keeper?->name,
                    'value' => round((float) ($values[$s->id]->v ?? 0), 2),
                    'items' => (int) ($values[$s->id]->n ?? 0),
                ]),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'users' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'canHeadOffice' => Building::seesAll($request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Store::create($this->validated($request));

        return back()->with('success', 'Store added.');
    }

    public function update(Request $request, Store $store): RedirectResponse
    {
        abort_unless(Store::query()->visibleTo($request->user())->whereKey($store->id)->exists(), 403);

        $data = $this->validated($request, $store);

        // Once stock has moved, the store stays where it is.
        if (StockMovement::where('store_id', $store->id)->exists()) {
            unset($data['building_id']);
        }

        $store->update($data);

        return back()->with('success', 'Store updated.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Store $store = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'keeper_id' => ['nullable', 'integer', 'exists:users,id'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $buildingId = $data['building_id'] ?? null;

        if ($buildingId) {
            $this->authorizeBuilding($request, (int) $buildingId);
        } elseif (! Building::seesAll($request->user())) {
            abort(403);   // a head-office store is created by owner / GM only
        }

        $taken = Store::query()->where('name', $data['name'])->where('building_id', $buildingId)->when($store, fn ($q) => $q->whereKeyNot($store->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'A store with this name already exists here.']);
        }

        $data['building_id'] = $buildingId;
        $data['keeper_id'] = $data['keeper_id'] ?? null;

        return $data;
    }
}
