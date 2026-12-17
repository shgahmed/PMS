<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\ExpenseCategory;

class ExpenseCategoryController
{
    public function index(): Response
    {
        return Inertia::render('Core/Expenses/Categories', [
            'categories' => ExpenseCategory::available()->withCount('expenses')->orderBy('type')->orderBy('name')
                ->get(['id', 'name', 'name_bn', 'type', 'module', 'is_active']),
            'types' => ExpenseCategory::TYPES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('core_expense_categories', 'name')->where('module', 'all')],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::in(ExpenseCategory::TYPES)],
        ]);

        ExpenseCategory::create($data + ['module' => 'all', 'is_active' => true]);

        return back()->with('success', 'Category added.');
    }

    public function update(Request $request, ExpenseCategory $category): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('core_expense_categories', 'name')->where('module', $category->module)->ignore($category->id)],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
        ]);

        $category->update($data);

        return back()->with('success', 'Category updated.');
    }
}
