<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\BankAccount;
use Modules\Core\Models\Building;
use Modules\Core\Models\Cheque;
use Modules\Core\Services\ChequeService;
use Modules\Core\Support\Money;

/** The cheque register: cheques we hold or have written, and where each one stands. */
class ChequeController
{
    use ScopesBuildings;

    public function __construct(private readonly ChequeService $cheques) {}

    private function find(Request $request, Cheque $cheque): Cheque
    {
        abort_unless(Cheque::query()->visibleTo($request->user())->whereKey($cheque->id)->exists(), 403);

        return $cheque;
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $base = Cheque::query()->visibleTo($user);

        $rows = (clone $base)->with(['building:id,name', 'bankAccount:id,bank_name,account_no'])
            ->when($request->string('direction')->toString(), fn ($q, $d) => $q->where('direction', $d))
            ->when($request->string('status')->toString(), function ($q, $s) {
                return $s === 'due' ? $q->whereIn('status', Cheque::LIVE)->whereDate('cheque_date', '<=', today()) : $q->where('status', $s);
            })
            ->when($request->filled('building_id'), fn ($q) => $request->input('building_id') === 'head_office'
                ? $q->whereNull('core_cheques.building_id') : $q->where('core_cheques.building_id', (int) $request->input('building_id')))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('party_name', 'like', "%{$s}%")->orWhere('cheque_no', 'like', "%{$s}%")->orWhere('bank_name', 'like', "%{$s}%")))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('cheque_date', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('cheque_date', '<=', $d))
            ->orderByRaw("case when status in ('pending','deposited') then 0 else 1 end")
            ->orderBy('cheque_date')->orderBy('id')
            ->paginate(30)->withQueryString()
            ->through(fn (Cheque $c) => [
                'id' => $c->id, 'direction' => $c->direction, 'cheque_no' => $c->cheque_no, 'bank_name' => $c->bank_name, 'party_name' => $c->party_name,
                'amount' => $c->amount, 'cheque_date' => $c->cheque_date->toDateString(), 'status' => $c->status, 'status_date' => $c->status_date?->toDateString(),
                'building' => $c->building?->name, 'note' => $c->note, 'due' => $c->isDue(), 'post_dated' => $c->isLive() && $c->cheque_date->gt(today()),
                'deposit_bank' => $c->bankAccount ? $c->bankAccount->bank_name.($c->bankAccount->account_no ? ' '.$c->bankAccount->account_no : '') : null,
                'linked' => $c->source_type !== null,
            ]);

        $live = fn ($direction) => Money::fmt(Money::cents((clone $base)->where('direction', $direction)->whereIn('status', Cheque::LIVE)->sum('amount')));

        return Inertia::render('Core/Cheques/Index', [
            'cheques' => $rows,
            'filters' => $request->only('direction', 'status', 'building_id', 'search', 'from', 'to'),
            'totals' => [
                'in_hand' => $live('received'), 'to_clear' => $live('issued'),
                'due' => (clone $base)->whereIn('status', Cheque::LIVE)->whereDate('cheque_date', '<=', today())->count(),
            ],
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'banks' => BankAccount::query()->where('is_active', true)->orderBy('bank_name')->get(['id', 'bank_name', 'account_no']),
            'seesAll' => Building::seesAll($user),
            'statuses' => [...Cheque::STATUSES, 'due'],
            'can' => ['manage' => $user->can('core.ledger.manage')],
        ]);
    }

    private function rules(): array
    {
        return [
            'direction' => ['required', Rule::in(Cheque::DIRECTIONS)],
            'cheque_no' => ['nullable', 'string', 'max:40'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'party_name' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'cheque_date' => ['required', 'date'],
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'note' => ['nullable', 'string', 'max:250'],
        ];
    }

    private function checkBuilding(Request $request, ?int $buildingId): void
    {
        if ($buildingId) {
            $this->authorizeBuilding($request, $buildingId);
        } else {
            abort_unless(Building::seesAll($request->user()), 403);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $this->checkBuilding($request, $data['building_id'] ?? null);
        $this->cheques->create($data, $request->user());

        return back()->with('success', 'Cheque added.');
    }

    public function update(Request $request, Cheque $cheque): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $this->find($request, $cheque);
        $this->checkBuilding($request, $data['building_id'] ?? null);
        $this->cheques->update($cheque, $data);

        return back()->with('success', 'Cheque saved.');
    }

    public function deposit(Request $request, Cheque $cheque): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date'], 'bank_account_id' => ['nullable', 'integer', 'exists:core_bank_accounts,id']]);
        $this->cheques->deposit($this->find($request, $cheque), $data['bank_account_id'] ?? null, $data['date']);

        return back()->with('success', 'Marked as deposited.');
    }

    public function clear(Request $request, Cheque $cheque): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date']]);
        $this->cheques->clear($this->find($request, $cheque), $data['date']);

        return back()->with('success', 'Marked as cleared.');
    }

    public function bounce(Request $request, Cheque $cheque): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date'], 'reason' => ['nullable', 'string', 'max:200']]);
        $this->cheques->bounce($this->find($request, $cheque), $data['date'], $data['reason'] ?? null, $request->user());

        return back()->with('success', 'Marked as bounced.');
    }

    public function cancel(Request $request, Cheque $cheque): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->cheques->cancel($this->find($request, $cheque), $data['reason'] ?? null);

        return back()->with('success', 'Cheque cancelled.');
    }
}