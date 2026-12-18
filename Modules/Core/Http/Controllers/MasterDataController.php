<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Models\ChargeType;

/** Administration → Master Data: manage dropdown lists used across the app. */
class MasterDataController
{
    public function __construct(private readonly MasterDataService $master) {}

    public function index(Request $request): Response
    {
        $type = $request->string('type')->toString() ?: MasterItem::TYPE_PROPERTY_CATEGORY;
        $specialTypes = ['expense_category', 'charge_type'];
        if (! in_array($type, [...MasterItem::TYPES, ...$specialTypes], true)) {
            $type = MasterItem::TYPE_PROPERTY_CATEGORY;
        }

        $payload = [
            'type' => $type,
            'types' => [
                ...MasterItem::TYPES,
                ...$specialTypes,
            ],
            'chargeTypes' => [],
        ];

        if ($type === 'expense_category') {
            $payload['expenseCategories'] = ExpenseCategory::available()->withCount('expenses')
                ->orderBy('type')->orderBy('name')
                ->get(['id', 'name', 'name_bn', 'type', 'module', 'is_active']);
            $payload['expenseTypes'] = ExpenseCategory::TYPES;
            $payload['items'] = [];
        } elseif ($type === 'charge_type') {
            $payload['chargeTypes'] = ChargeType::query()->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'code', 'name', 'name_bn', 'sort_order', 'is_active']);
            $payload['items'] = [];
            $payload['expenseCategories'] = [];
            $payload['expenseTypes'] = [];
        } else {
            $payload['items'] = MasterItem::query()->ofType($type)->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'type', 'code', 'name', 'name_bn', 'sort_order', 'is_active', 'is_system']);
            $payload['expenseCategories'] = [];
            $payload['expenseTypes'] = [];
        }

        return Inertia::render('Admin/MasterData/Index', $payload);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(MasterItem::TYPES)],
            'code' => ['required', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        $this->master->create($data['type'], $data);

        return back()->with('success', 'Master item added.');
    }

    public function update(Request $request, MasterItem $item): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        $this->master->update($item, $data);

        return back()->with('success', 'Master item updated.');
    }

    public function destroy(MasterItem $item): RedirectResponse
    {
        $this->master->delete($item);

        return back()->with('success', 'Master item removed.');
    }

    public function storeExpense(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('core_expense_categories', 'name')->where('module', 'all')],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::in(ExpenseCategory::TYPES)],
        ]);

        ExpenseCategory::create($data + ['module' => 'all', 'is_active' => true]);

        return back()->with('success', 'Category added.');
    }

    public function updateExpense(Request $request, ExpenseCategory $category): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('core_expense_categories', 'name')->where('module', $category->module)->ignore($category->id)],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
        ]);

        $category->update($data);

        return back()->with('success', 'Category updated.');
    }

    public function storeCharge(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('rental_charge_types', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'name_bn' => ['nullable', 'string', 'max:100'],
        ]);

        $code = strtolower(trim($data['code']));
        $code = preg_replace('/[^a-z0-9_]+/', '_', $code) ?? '';
        $code = trim($code, '_');

        ChargeType::create([
            'code' => $code,
            'name' => trim($data['name']),
            'name_bn' => isset($data['name_bn']) && trim((string) $data['name_bn']) !== '' ? trim($data['name_bn']) : null,
            'sort_order' => (int) ChargeType::query()->max('sort_order') + 1,
            'is_active' => true,
        ]);

        return back()->with('success', 'Charge type added.');
    }

    public function updateCharge(Request $request, ChargeType $chargeType): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'name_bn' => ['nullable', 'string', 'max:100'],
            'is_active' => ['required', 'boolean'],
        ]);

        $chargeType->update($data);

        return back()->with('success', 'Charge type updated.');
    }
}
