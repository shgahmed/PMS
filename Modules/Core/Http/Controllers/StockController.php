<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Item;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\StockDoc;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Store;
use Modules\Core\Support\InventoryAbility;

/** Stock overview (what is where, what is running low) and the stock card of one item. */
class StockController
{
    public function index(Request $request): Response|RedirectResponse
    {
        if (! InventoryAbility::canManage($request->user())) {
            abort_unless(InventoryAbility::canAccess($request->user()), 403);

            return redirect()->route(InventoryAbility::homeRoute($request->user()));
        }

        $stores = Store::query()->visibleTo($request->user())->with('building:id,name')->orderBy('name')->get();
        $storeIds = $stores->pluck('id');
        $flow = $request->string('flow')->toString();
        $flow = in_array($flow, ['receipt', 'issue'], true) ? $flow : '';

        $base = StockBalance::query()
            ->join('core_items as i', 'i.id', '=', 'core_stock_balances.item_id')
            ->join('core_stores as s', 's.id', '=', 'core_stock_balances.store_id')
            ->whereIn('core_stock_balances.store_id', $storeIds)
            ->where(fn ($w) => $w->where('core_stock_balances.qty', '>', 0)->orWhere('i.min_stock', '>', 0));

        $low = fn ($q) => $q->where('i.min_stock', '>', 0)->where('i.is_active', true)->whereColumn('core_stock_balances.qty', '<', 'i.min_stock');

        $summary = [
            'value' => round((float) (clone $base)->sum(DB::raw('core_stock_balances.qty * core_stock_balances.avg_cost')), 2),
            'items' => (clone $base)->where('core_stock_balances.qty', '>', 0)->distinct()->count('core_stock_balances.item_id'),
            'low' => $low(clone $base)->count(),
        ];

        $rows = null;
        $docs = null;

        if ($flow !== '') {
            $docs = StockDoc::query()
                ->where('type', $flow)
                ->where(fn ($q) => $q->whereIn('store_id', $storeIds)->orWhereIn('to_store_id', $storeIds))
                ->when($request->integer('store_id'), fn ($q, $id) => $q->where('store_id', $id))
                ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('date', '>=', $d))
                ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('date', '<=', $d))
                ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w
                    ->where('doc_no', 'like', "%{$s}%")
                    ->orWhere('reference', 'like', "%{$s}%")
                    ->orWhere('purpose', 'like', "%{$s}%")))
                ->with(['store:id,name', 'vendor:id,name', 'building:id,name', 'purchaseOrder:id,po_no', 'creator:id,name'])
                ->withCount('lines')
                ->orderByDesc('date')->orderByDesc('id')
                ->paginate(25)->withQueryString()
                ->through(fn (StockDoc $d) => [
                    'id' => $d->id,
                    'doc_no' => $d->doc_no,
                    'type' => $d->type,
                    'date' => $d->date->toDateString(),
                    'store' => $d->store?->name,
                    'vendor' => $d->vendor?->name,
                    'building' => $d->building?->name,
                    'po_no' => $d->purchaseOrder?->po_no,
                    'purpose' => $d->purpose,
                    'lines' => $d->lines_count,
                    'total' => (float) $d->total_value,
                    'by' => $d->creator?->name,
                ]);
        } else {
            $rows = (clone $base)
                ->when($request->integer('store_id'), fn ($q, $id) => $q->where('core_stock_balances.store_id', $id))
                ->when($request->string('category')->toString(), fn ($q, $c) => $q->where('i.category', $c))
                ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('i.name', 'like', "%{$s}%")->orWhere('i.code', 'like', "%{$s}%")))
                ->when($request->boolean('low'), $low)
                ->orderBy('i.name')->orderBy('s.name')
                ->select('core_stock_balances.*', 'i.name as item_name', 'i.code', 'i.unit', 'i.category', 'i.min_stock', 's.name as store_name')
                ->paginate(25)->withQueryString()
                ->through(fn ($r) => [
                    'id' => $r->id,
                    'item_id' => $r->item_id,
                    'item' => $r->item_name,
                    'code' => $r->code,
                    'unit' => $r->unit,
                    'category' => $r->category,
                    'store_id' => $r->store_id,
                    'store' => $r->store_name,
                    'qty' => (float) $r->qty,
                    'avg_cost' => (float) $r->avg_cost,
                    'value' => round((float) $r->qty * (float) $r->avg_cost, 2),
                    'min_stock' => (float) $r->min_stock,
                    'is_low' => (float) $r->min_stock > 0 && (float) $r->qty < (float) $r->min_stock,
                ]);
        }

        return Inertia::render('Core/Inventory/Index', [
            'rows' => $rows,
            'docs' => $docs,
            'summary' => $summary,
            'stores' => $stores->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name, 'building' => $s->building?->name]),
            'categories' => Item::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            'filters' => $request->only('store_id', 'category', 'search', 'low', 'flow', 'from', 'to'),
        ]);
    }

    /** Every movement of one item: the "stock card". */
    public function card(Request $request, Item $item): Response
    {
        $stores = Store::query()->visibleTo($request->user())->orderBy('name')->get(['core_stores.id', 'name']);

        $movements = StockMovement::query()
            ->where('item_id', $item->id)
            ->whereIn('store_id', $stores->pluck('id'))
            ->when($request->integer('store_id'), fn ($q, $id) => $q->where('store_id', $id))
            ->with(['doc:id,doc_no,type,purpose,reference', 'store:id,name'])
            ->orderByDesc('id')
            ->paginate(30)->withQueryString()
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'date' => $m->date->toDateString(),
                'store' => $m->store?->name,
                'doc_id' => $m->doc_id,
                'doc_no' => $m->doc?->doc_no,
                'type' => $m->doc?->type,
                'note' => $m->doc?->purpose ?: $m->doc?->reference,
                'qty' => (float) $m->qty,
                'unit_cost' => (float) $m->unit_cost,
                'balance' => (float) $m->balance_after,
            ]);

        $balances = StockBalance::query()->where('item_id', $item->id)->whereIn('store_id', $stores->pluck('id'))->with('store:id,name')->get()
            ->map(fn (StockBalance $b) => ['store' => $b->store?->name, 'qty' => (float) $b->qty, 'avg_cost' => (float) $b->avg_cost, 'value' => $b->value()]);

        return Inertia::render('Core/Inventory/Card', [
            'item' => $item->only(['id', 'code', 'name', 'unit', 'category', 'min_stock']),
            'movements' => $movements,
            'balances' => $balances,
            'stores' => $stores,
            'filters' => $request->only('store_id'),
        ]);
    }
}
