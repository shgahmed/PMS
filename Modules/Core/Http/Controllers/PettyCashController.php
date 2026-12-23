<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Services\PettyCashService;

class PettyCashController
{
    use ScopesBuildings;

    public function __construct(private readonly PettyCashService $petty) {}

    /** Managers see every account of their buildings; everybody else only the one they hold. */
    private function visibleAccounts(Request $request): Builder
    {
        $user = $request->user();
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return PettyCashAccount::query()
            ->where(function ($q) use ($ids, $user) {
                $q->whereIn('building_id', $ids);
                if (Building::seesAll($user)) {
                    $q->orWhereNull('building_id');
                }
            })
            ->when(! $user->can('core.pettycash.manage'), fn ($q) => $q->where('holder_id', $user->id));
    }

    private function account(Request $request, int $id): PettyCashAccount
    {
        return $this->visibleAccounts($request)->findOrFail($id);
    }

    public function index(Request $request): Response
    {
        $accounts = $this->visibleAccounts($request)->with(['building:id,name', 'holder:id,name'])
            ->orderByDesc('is_active')->orderBy('building_id')->get()
            ->map(fn (PettyCashAccount $a) => [
                'id' => $a->id, 'building' => $a->building?->name, 'holder' => $a->holder?->name,
                'float_amount' => $a->float_amount, 'balance' => $a->balance, 'is_active' => $a->is_active,
            ]);

        $manage = $request->user()->can('core.pettycash.manage') || $request->user()->can('core.pettycash.open');

        return Inertia::render('Core/PettyCash/Index', [
            'accounts' => $accounts,
            'canManage' => $manage,
            'seesAll' => Building::seesAll($request->user()),
            'buildings' => $manage ? $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']) : [],
            'users' => $manage ? User::where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['nullable', 'integer'],
            'holder_id' => ['required', Rule::exists('users', 'id')],
            'float_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ]);

        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } else {
            abort_unless(Building::seesAll($request->user()), 403);
            $data['building_id'] = null;
        }

        $account = $this->petty->open($data, $request->user());

        return redirect()->route('core.pettycash.show', $account)->with('success', 'Petty cash account opened.');
    }

    public function show(Request $request, int $account): Response
    {
        $acc = $this->account($request, $account)->load(['building:id,name', 'holder:id,name']);

        return Inertia::render('Core/PettyCash/Show', [
            'account' => [
                'id' => $acc->id, 'building' => $acc->building?->name, 'holder' => $acc->holder?->name,
                'float_amount' => $acc->float_amount, 'balance' => $acc->balance, 'is_active' => $acc->is_active,
            ],
            'txns' => $acc->txns()->with('expense:id,voucher_no')->orderByDesc('date')->orderByDesc('id')->limit(200)->get()
                ->map(fn ($t) => [
                    'id' => $t->id, 'date' => $t->date->toDateString(), 'type' => $t->type, 'amount' => $t->amount,
                    'note' => $t->note, 'expense_id' => $t->expense_id, 'voucher_no' => $t->expense?->voucher_no,
                ]),
            'canManage' => $request->user()->can('core.pettycash.manage'),
            'today' => now()->toDateString(),
        ]);
    }

    /** Top up the float ("replenish") after the holder has spent from it — waits for Approvals unless the user may approve. */
    public function replenish(Request $request, int $account): RedirectResponse
    {
        $acc = $this->account($request, $account);
        $data = $this->validatedTxn($request);
        $result = $this->petty->requestDeposit($acc, 'replenish', $data['amount'], $data['date'], $data['note'] ?? null, $request->user());

        return back()->with('success', $result['approval']->status === 'approved'
            ? 'Petty cash replenished.'
            : 'Replenish sent for approval.');
    }

    /** Holder gives unused cash back — waits for Approvals unless the user may approve. */
    public function returnCash(Request $request, int $account): RedirectResponse
    {
        $acc = $this->account($request, $account);
        $data = $this->validatedTxn($request);
        $result = $this->petty->returnCash($acc, $data['amount'], $data['date'], $data['note'] ?? null, $request->user());

        return back()->with('success', $result['approval']->status === 'approved'
            ? 'Cash returned.'
            : 'Return sent for approval.');
    }

    public function toggle(Request $request, int $account): RedirectResponse
    {
        $acc = $this->account($request, $account);
        $acc->update(['is_active' => ! $acc->is_active]);

        return back()->with('success', $acc->is_active ? 'Account re-opened.' : 'Account closed.');
    }

    /** @return array<string, mixed> */
    private function validatedTxn(Request $request): array
    {
        return $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
    }
}
