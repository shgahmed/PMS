<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Item;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\StockDocLine;
use Modules\Core\Services\MasterDataService;

/** The item catalogue. */
class ItemController
{
    public function __construct(private readonly MasterDataService $master) {}

    public function index(Request $request): Response
    {
        $items = Item::query()
            ->withSum('balances as on_hand', 'qty')
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->when($request->string('category')->toString(), fn ($q, $c) => $q->where('category', $c))
            ->orderByDesc('is_active')->orderBy('name')
            ->paginate(25)->withQueryString()
            ->through(fn (Item $i) => $i->only(['id', 'code', 'name', 'category', 'unit', 'is_active', 'notes']) + [
                'min_stock' => (float) $i->min_stock,
                'unit_cost' => (float) $i->unit_cost,
                'on_hand' => (float) ($i->on_hand ?? 0),
            ]);

        return Inertia::render('Core/Inventory/Items', [
            'items' => $items,
            'filters' => $request->only('search', 'category'),
            'units' => $this->master->codes(MasterItem::TYPE_INVENTORY_UNIT),
            'categories' => Item::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Item::create($this->validated($request));

        return back()->with('success', 'Item added.');
    }

    public function update(Request $request, Item $item): RedirectResponse
    {
        $item->update($this->validated($request, $item));

        return back()->with('success', 'Item updated.');
    }

    /** An item that was ever stocked is only switched off, so its history stays readable. */
    public function destroy(Item $item): RedirectResponse
    {
        if ($item->balances()->where('qty', '<>', 0)->exists() || StockDocLine::where('item_id', $item->id)->exists()) {
            $item->update(['is_active' => false]);

            return back()->with('success', 'Item has stock history, so it was deactivated instead of deleted.');
        }

        $item->delete();

        return back()->with('success', 'Item deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Item $item = null): array
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40', Rule::unique('core_items', 'code')->ignore($item?->id)],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:60'],
            'unit' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_INVENTORY_UNIT))],
            'min_stock' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $data['code'] = ($data['code'] ?? '') === '' ? null : $data['code'];

        return $data;
    }
}
