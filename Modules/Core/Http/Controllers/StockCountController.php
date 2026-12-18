<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Item;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\Store;
use Modules\Core\Services\StockService;
use Modules\Core\Support\InventoryAbility;

/** Physical stock count of one store: type what is on the shelf, only differences are posted. */
class StockCountController
{
    public function __construct(private readonly StockService $stock) {}

    public function create(Request $request): Response
    {
        abort_unless(InventoryAbility::canCount($request->user()), 403);

        $stores = Store::query()->visibleTo($request->user())->where('is_active', true)->with('building:id,name')->orderBy('name')->get();
        $store = $stores->firstWhere('id', $request->integer('store_id')) ?? $stores->first();

        $items = collect();
        if ($store) {
            $onHand = StockBalance::query()->where('store_id', $store->id)->pluck('qty', 'item_id');

            $items = Item::query()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $onHand->keys()))->orderBy('name')->get()
                ->filter(fn (Item $i) => $i->is_active || (float) ($onHand[$i->id] ?? 0) !== 0.0)
                ->map(fn (Item $i) => ['item_id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'system' => (float) ($onHand[$i->id] ?? 0)])
                ->values();
        }

        return Inertia::render('Core/Inventory/Count', [
            'stores' => $stores->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name, 'building' => $s->building?->name]),
            'storeId' => $store?->id,
            'items' => $items,
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(InventoryAbility::canCount($request->user()), 403);

        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:core_stores,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'counts' => ['required', 'array', 'max:1000'],
            'counts.*.item_id' => ['required', 'integer', 'exists:core_items,id'],
            'counts.*.counted' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $doc = $this->stock->count($data, $request->user());

        return $doc
            ? redirect()->route('core.inventory.documents.show', $doc)->with('success', "{$doc->doc_no} - stock corrected.")
            : redirect()->route(InventoryAbility::homeRoute($request->user()))->with('success', 'Count matches the books. Nothing to correct.');
    }
}
