<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Services\BudgetService;
use Modules\Core\Support\Money;

/** Planned cost per building / category / month, and the plan against what was really spent. */
class BudgetController
{
    use ScopesBuildings;

    public function __construct(private readonly BudgetService $budgets) {}

    /** "" = everything the user may see, "head_office", or one building id. */
    private function scope(Request $request, ?string $selection): array
    {
        $seesAll = Building::seesAll($request->user());

        if ($selection === 'head_office') {
            abort_unless($seesAll, 403);

            return ['ids' => [], 'head' => true];
        }
        if ($selection !== null && $selection !== '') {
            $this->authorizeBuilding($request, (int) $selection);

            return ['ids' => [(int) $selection], 'head' => false];
        }

        return ['ids' => $this->visibleBuildings($request)->pluck('core_buildings.id')->all(), 'head' => $seesAll];
    }

    private function years(): array
    {
        return range(today()->year - 2, today()->year + 1);
    }

    private function buildingList(Request $request)
    {
        return $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'core_buildings.name']);
    }

    public function index(Request $request): Response
    {
        $year = $request->integer('year') ?: today()->year;
        $month = $request->has('month') ? (is_numeric($request->input('month')) ? max(1, min(12, $request->integer('month'))) : null) : today()->month;
        $selection = $request->string('building_id')->toString();
        $scope = $this->scope($request, $selection);

        $figures = $this->budgets->figures($scope['ids'], $scope['head'], $year, $month);

        $categories = ExpenseCategory::query()->whereIn('id', collect($figures)->pluck('category_id')->unique())->get()->keyBy('id');
        $buildings = Building::query()->whereIn('id', collect($figures)->pluck('building_id')->filter()->unique())->pluck('name', 'id');

        $sum = fn (array $rows) => ['budget' => array_sum(array_column($rows, 'budget')), 'actual' => array_sum(array_column($rows, 'actual'))];
        $line = function (int $budget, int $actual) {
            return [
                'budget' => Money::fmt($budget), 'actual' => Money::fmt($actual), 'left' => Money::fmt($budget - $actual),
                'percent' => $budget > 0 ? round($actual * 100 / $budget, 1) : null,
                'state' => BudgetService::state($budget, $actual),
            ];
        };

        $byCategory = collect($figures)->groupBy('category_id')->map(function ($rows, $id) use ($categories, $sum, $line) {
            $t = $sum($rows->all());
            $c = $categories[$id] ?? null;

            return ['category_id' => (int) $id, 'name' => $c?->name, 'name_bn' => $c?->name_bn, 'type' => $c?->type] + $line($t['budget'], $t['actual']);
        })->sortBy('name')->values();

        $byBuilding = collect($figures)->groupBy(fn ($r) => $r['building_id'] ?? 0)->map(function ($rows, $id) use ($buildings, $sum, $line) {
            $t = $sum($rows->all());

            return ['building_id' => (int) $id ?: null, 'name' => $id ? ($buildings[$id] ?? '#'.$id) : null] + $line($t['budget'], $t['actual']);
        })->sortBy(fn ($r) => $r['name'] ?? '')->values();

        $byMonth = $month ? [] : collect(range(1, 12))->map(function ($m) use ($figures, $sum, $line) {
            $t = $sum(array_filter($figures, fn ($r) => $r['month'] === $m));

            return ['month' => $m] + $line($t['budget'], $t['actual']);
        })->all();

        $total = $sum($figures);

        return Inertia::render('Core/Budget/Index', [
            'filters' => ['building_id' => $selection, 'year' => $year, 'month' => $month],
            'buildings' => $this->buildingList($request),
            'canHeadOffice' => Building::seesAll($request->user()),
            'canManage' => $request->user()->can('core.budget.manage'),
            'years' => $this->years(),
            'rows' => $byCategory,
            'byBuilding' => $selection === '' ? $byBuilding : [],
            'byMonth' => $byMonth,
            'totals' => $line($total['budget'], $total['actual']),
        ]);
    }

    public function edit(Request $request): Response
    {
        $year = $request->integer('year') ?: today()->year;
        $selection = $request->string('building_id')->toString();
        if ($selection === '') {
            $first = $this->buildingList($request)->first();
            $selection = $first ? (string) $first->id : (Building::seesAll($request->user()) ? 'head_office' : '');
        }
        abort_if($selection === '', 404);
        $this->scope($request, $selection);   // authorises

        $buildingId = $selection === 'head_office' ? null : (int) $selection;

        return Inertia::render('Core/Budget/Edit', [
            'filters' => ['building_id' => $selection, 'year' => $year],
            'buildings' => $this->buildingList($request),
            'canHeadOffice' => Building::seesAll($request->user()),
            'years' => $this->years(),
            'categories' => ExpenseCategory::query()->available()->where('is_active', true)->orderBy('type')->orderBy('name')->get(['id', 'name', 'name_bn', 'type']),
            'plan' => (object) $this->budgets->plan($buildingId, $year),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'string'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'amounts' => ['present', 'array'],
            'amounts.*' => ['array'],
            'amounts.*.*' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ]);
        $this->scope($request, $data['building_id']);
        $buildingId = $data['building_id'] === 'head_office' ? null : (int) $data['building_id'];

        $result = $this->budgets->save($buildingId, (int) $data['year'], $data['amounts'], $request->user());

        return redirect()->route('core.budget.index', ['building_id' => $data['building_id'], 'year' => $data['year'], 'month' => ''])
            ->with('success', $result['pending']
                ? 'Budget sent for approval.'
                : "Budget saved ({$result['touched']} changes).");
    }

    public function copy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'string'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'from_year' => ['required', 'integer', 'between:2000,2100'],
            'percent' => ['nullable', 'numeric', 'between:-90,500'],
        ]);
        $this->scope($request, $data['building_id']);
        $buildingId = $data['building_id'] === 'head_office' ? null : (int) $data['building_id'];

        $n = $this->budgets->copyYear($buildingId, (int) $data['from_year'], (int) $data['year'], (float) ($data['percent'] ?? 0), $request->user());

        return redirect()->route('core.budget.edit', ['building_id' => $data['building_id'], 'year' => $data['year']])->with('success', "$n budget lines copied.");
    }
}