<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Account;
use Modules\Core\Support\AccountCatalog;

/** The chart of accounts. The program's own accounts can be renamed but not moved, retyped or deleted. */
class LedgerAccountController
{
    public function index(): Response
    {
        $accounts = Account::query()->withCount('lines')->orderBy('code')->get()->map(fn (Account $a) => [
            'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'name_bn' => $a->name_bn, 'type' => $a->type, 'group' => $a->group,
            'description' => $a->description, 'is_system' => $a->is_system, 'is_active' => $a->is_active, 'lines' => $a->lines_count,
        ]);

        return Inertia::render('Core/Ledger/Accounts', ['accounts' => $accounts, 'types' => AccountCatalog::TYPES]);
    }

    private function rules(?Account $account = null): array
    {
        return [
            'code' => ['required', 'string', 'max:12', 'regex:/^[0-9A-Za-z.\-]+$/', Rule::unique('core_accounts', 'code')->ignore($account?->id)],
            'name' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::in(AccountCatalog::TYPES)],
            'group' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:250'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        Account::create($request->validate($this->rules()) + ['is_system' => false]);

        return back()->with('success', 'Account added.');
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate($this->rules($account));

        if ($account->is_system) {
            // the program finds these by their key, so their kind and number stay; the wording can change
            $data = collect($data)->only(['name', 'name_bn', 'group', 'description'])->all();
        } elseif ($data['type'] !== $account->type && $account->lines()->exists()) {
            throw ValidationException::withMessages(['type' => 'This account already has entries, so its type cannot change.']);
        }

        $account->update($data);

        return back()->with('success', 'Account saved.');
    }

    public function destroy(Account $account): RedirectResponse
    {
        if ($account->is_system) {
            throw ValidationException::withMessages(['account' => 'A system account cannot be removed.']);
        }
        if ($account->lines()->exists()) {
            $account->update(['is_active' => false]);

            return back()->with('success', 'The account has entries, so it was switched off instead of deleted.');
        }

        $account->delete();

        return back()->with('success', 'Account removed.');
    }
}