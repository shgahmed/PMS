<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Item;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\StockDoc;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\StockService;

/** Goods received, issued, transferred and adjusted. */
class StockDocController
{
    use ScopesBuildings;

    public function __construct(private readonly StockService $stock) {}

    private function visibleDocs(Request $request)
    {
        $ids = Store::query()->visibleTo($request->user())->select('core_stores.id');

        return StockDoc::query()->where(fn ($q) => $q->whereIn('store_id', $ids)->orWhereIn('to_store_id', $ids));
    }

    public function index(Request $request): Response
    {
        $docs = $this->visibleDocs($request)
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->when($request->integer('store_id'), fn ($q, $id) => $q->where(fn ($w) => $w->where('store_id', $id)->orWhere('to_store_id', $id)))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('doc_no', 'like', "%{$s}%")->orWhere('reference', 'like', "%{$s}%")->orWhere('purpose', 'like', "%{$s}%")))
            ->with(['store:id,name', 'toStore:id,name', 'vendor:id,name', 'building:id,name', 'creator:id,name'])
            ->withCount('lines')
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (StockDoc $d) => [
                'id' => $d->id,
                'doc_no' => $d->doc_no,
                'type' => $d->type,
                'date' => $d->date->toDateString(),
                'store' => $d->store?->name,
                'to_store' => $d->toStore?->name,
                'vendor' => $d->vendor?->name,
                'building' => $d->building?->name,
                'lines' => $d->lines_count,
                'total' => (float) $d->total_value,
                'by' => $d->creator?->name,
            ]);

        return Inertia::render('Core/Inventory/Documents', [
            'docs' => $docs,
            'types' => StockDoc::TYPES,
            'stores' => Store::query()->visibleTo($request->user())->orderBy('name')->get(['core_stores.id', 'name']),
            'filters' => $request->only('type', 'store_id', 'from', 'to', 'search'),
        ]);
    }

    public function create(Request $request, string $type): Response
    {
        abort_unless(in_array($type, StockDoc::TYPES, true), 404);

        $stores = Store::query()->visibleTo($request->user())->where('is_active', true)->with('building:id,name')->orderBy('name')->get();

        // quantity on hand per store, so the form can warn before posting
        $onHand = [];
        foreach (StockBalance::query()->whereIn('store_id', $stores->pluck('id'))->get(['store_id', 'item_id', 'qty']) as $b) {
            $onHand[$b->store_id][$b->item_id] = (float) $b->qty;
        }

        return Inertia::render('Core/Inventory/DocumentForm', [
            'type' => $type,
            'stores' => $stores->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name, 'building_id' => $s->building_id, 'building' => $s->building?->name]),
            'items' => Item::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'unit_cost'])
                ->map(fn (Item $i) => $i->only(['id', 'code', 'name', 'unit']) + ['unit_cost' => (float) $i->unit_cost]),
            'onHand' => (object) $onHand,
            'buildings' => $this->visibleBuildings($request)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']),
            'vendors' => Vendor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'today' => today()->toDateString(),
            'storeId' => $request->integer('store_id') ?: null,
        ]);
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        abort_unless(in_array($type, StockDoc::TYPES, true), 404);

        $rules = [
            'store_id' => ['required', 'integer', 'exists:core_stores,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'exists:core_items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:'.($type === 'adjustment' ? '-99999999' : '0.001'), 'max:99999999'],
        ] + match ($type) {
            'receipt' => [
                'vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
                'reference' => ['nullable', 'string', 'max:100'],
                'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
            ],
            'issue' => [
                'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
                'purpose' => ['nullable', 'string', 'max:255'],
            ],
            'transfer' => ['to_store_id' => ['required', 'integer', 'exists:core_stores,id']],
            'adjustment' => ['purpose' => ['required', 'string', 'max:255']],
        };

        $data = $request->validate($rules);

        $doc = match ($type) {
            'receipt' => $this->stock->receive($data, $request->user()),
            'issue' => $this->stock->issue($data, $request->user()),
            'transfer' => $this->stock->transfer($data, $request->user()),
            'adjustment' => $this->stock->adjust($data, $request->user()),
        };

        return redirect()->route('core.inventory.documents.show', $doc)->with('success', "{$doc->doc_no} saved.");
    }

    public function show(Request $request, StockDoc $doc): Response
    {
        abort_unless($this->visibleDocs($request)->whereKey($doc->id)->exists(), 403);

        $doc->load(['store:id,name', 'toStore:id,name', 'vendor:id,name', 'building:id,name', 'creator:id,name', 'lines.item:id,code,name,unit']);

        return Inertia::render('Core/Inventory/DocumentShow', [
            'doc' => [
                'id' => $doc->id,
                'doc_no' => $doc->doc_no,
                'type' => $doc->type,
                'date' => $doc->date->toDateString(),
                'store' => $doc->store?->name,
                'to_store' => $doc->toStore?->name,
                'vendor' => $doc->vendor?->name,
                'building' => $doc->building?->name,
                'reference' => $doc->reference,
                'purpose' => $doc->purpose,
                'notes' => $doc->notes,
                'total' => (float) $doc->total_value,
                'by' => $doc->creator?->name,
                'created_at' => $doc->created_at?->format('Y-m-d H:i'),
                'lines' => $doc->lines->map(fn ($l) => [
                    'id' => $l->id,
                    'item_id' => $l->item_id,
                    'item' => $l->item?->name,
                    'code' => $l->item?->code,
                    'unit' => $l->item?->unit,
                    'qty' => (float) $l->qty,
                    'unit_cost' => (float) $l->unit_cost,
                    'value' => round(abs((float) $l->qty) * (float) $l->unit_cost, 2),
                ]),
            ],
        ]);
    }
}
