<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Services\LedgerService;
use Modules\Core\Services\OpeningBalanceService;
use Modules\Core\Support\Money;

/** Starting figures of the books. A whole-company job (only people who see every building). */
class OpeningBalanceController
{
    public function __construct(private readonly OpeningBalanceService $opening, private readonly LedgerService $ledger) {}

    public function index(Request $request): Response
    {
        abort_unless(Building::seesAll($request->user()), 403);

        $current = $this->opening->current()?->load('lines');

        return Inertia::render('Core/Ledger/Opening', [
            'accounts' => $this->opening->eligible()->map(fn ($a) => $a->only(['id', 'code', 'name', 'name_bn', 'type', 'group'])),
            'buildings' => Building::query()->orderBy('name')->get(['id', 'name', 'code']),
            'current' => $current ? [
                'id' => $current->id, 'entry_no' => $current->entry_no, 'date' => $current->date->toDateString(),
                'lines' => $current->lines->reject(fn ($l) => $l->memo === OpeningBalanceService::PLUG_MEMO)->map(fn ($l) => [
                    'account_id' => $l->account_id, 'building_id' => $l->building_id,
                    'debit' => Money::cents($l->debit) ? $l->debit : '', 'credit' => Money::cents($l->credit) ? $l->credit : '',
                ])->values(),
                'plug' => optional($current->lines->firstWhere('memo', OpeningBalanceService::PLUG_MEMO), fn ($l) => [
                    'side' => Money::cents($l->debit) ? 'debit' : 'credit', 'amount' => Money::cents($l->debit) ? $l->debit : $l->credit,
                ]),
            ] : null,
            'closedThrough' => $this->ledger->closedThrough()?->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Building::seesAll($request->user()), 403);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.account_id' => ['required', 'integer', 'exists:core_accounts,id'],
            'lines.*.building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ]);

        $entry = $this->opening->save($data['date'], $data['lines'], $request->user());

        return redirect()->route('core.ledger.show', $entry)->with('success', 'Opening balances saved.');
    }
}