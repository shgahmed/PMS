<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Support\Money;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\OtherIncome;

/** Income that is not rent: parking, billboard, tower, hall hire, vending, interest ... */
class OtherIncomeController
{
    use ScopesBuildings;

    public function __construct(private readonly MasterDataService $master) {}

    public function index(Request $request): Response
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $sources = $this->master->options(MasterItem::TYPE_INCOME_SOURCE);

        $query = OtherIncome::query()->whereIn('building_id', $ids)
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('source')->toString(), fn ($q, $s) => $q->where('source', $s))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('date', '<=', $d));

        $rows = (clone $query)->with(['building:id,name', 'creator:id,name'])
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (OtherIncome $i) => [
                'id' => $i->id, 'date' => $i->date->toDateString(), 'building' => $i->building?->name, 'source' => $i->source,
                'amount' => $i->amount, 'note' => $i->note, 'creator' => $i->creator?->name,
            ]);

        return Inertia::render('Rental/Income/Index', [
            'incomes' => $rows,
            'total' => Money::fmt(Money::cents($query->sum('amount'))),
            'filters' => $request->only('building_id', 'source', 'from', 'to'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'sources' => $sources,
            'canManage' => $request->user()->can('rental.income.manage'),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'source' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_INCOME_SOURCE))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $this->authorizeBuilding($request, (int) $data['building_id']);

        OtherIncome::create($data + ['created_by' => $request->user()->id]);

        return back()->with('success', 'Income recorded.');
    }

    public function destroy(Request $request, OtherIncome $income): RedirectResponse
    {
        $this->authorizeBuilding($request, $income->building_id);
        $income->delete();

        return back()->with('success', 'Income entry deleted.');
    }
}
