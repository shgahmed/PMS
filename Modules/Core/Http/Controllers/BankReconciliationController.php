<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Account;
use Modules\Core\Models\BankAccount;
use Modules\Core\Models\BankReconciliation;
use Modules\Core\Models\Building;
use Modules\Core\Services\BankReconciliationService;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Support\Money;

/** Bank accounts and matching them to the bank's statement. A whole-company job, so only people who see every building do it. */
class BankReconciliationController
{
    public function __construct(private readonly BankReconciliationService $service, private readonly LedgerReportService $report) {}

    private function guard(Request $request): void
    {
        abort_unless(Building::seesAll($request->user()), 403);
    }

    public function index(Request $request): Response
    {
        $this->guard($request);

        $banks = BankAccount::query()->with('account:id,code,name')->orderBy('bank_name')->get()->map(function (BankAccount $b) {
            $draft = $this->service->draft($b);
            $last = $this->service->last($b);

            return [
                'id' => $b->id, 'bank_name' => $b->bank_name, 'branch' => $b->branch, 'account_no' => $b->account_no, 'account_title' => $b->account_title,
                'is_active' => $b->is_active, 'code' => $b->account->code,
                'book_balance' => Money::fmt($this->report->balanceOfAccount($b->account_id)),
                'draft_id' => $draft?->id,
                'last' => $last ? ['date' => $last->statement_date->toDateString(), 'balance' => $last->statement_balance] : null,
            ];
        });

        return Inertia::render('Core/Ledger/Banks', [
            'banks' => $banks,
            // an asset account (not cash, not already a bank) may be turned into a bank account instead of making a new one
            'candidates' => Account::query()->where('type', 'asset')->where('is_active', true)
                ->whereNotIn('id', BankAccount::query()->pluck('account_id'))->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'account_no' => ['nullable', 'string', 'max:50'],
            'account_title' => ['nullable', 'string', 'max:120'],
            'account_id' => ['nullable', 'integer', 'exists:core_accounts,id'],
        ]);
        $this->service->addBankAccount($data);

        return back()->with('success', 'Bank account added.');
    }

    public function update(Request $request, BankAccount $bank): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'account_no' => ['nullable', 'string', 'max:50'],
            'account_title' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $bank->update($data);

        return back()->with('success', 'Bank account saved.');
    }

    public function start(Request $request, BankAccount $bank): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'statement_date' => ['required', 'date'],
            'statement_balance' => ['required', 'numeric', 'min:-999999999999', 'max:999999999999'],
            'note' => ['nullable', 'string', 'max:250'],
        ]);
        $rec = $this->service->start($bank, $data['statement_date'], $data['statement_balance'], $data['note'] ?? null, $request->user());

        return redirect()->route('core.ledger.banks.reconcile', $rec);
    }

    public function show(Request $request, BankReconciliation $rec): Response
    {
        $this->guard($request);
        $rec->load('bankAccount.account');

        $lines = $this->service->candidates($rec)->map(fn ($l) => [
            'id' => $l->id, 'date' => substr((string) $l->entry_date, 0, 10), 'entry_id' => $l->entry_id, 'entry_no' => $l->entry_no,
            'memo' => $l->memo ?: $l->entry_memo,
            'debit' => Money::cents($l->debit) ? Money::fmt(Money::cents($l->debit)) : null,
            'credit' => Money::cents($l->credit) ? Money::fmt(Money::cents($l->credit)) : null,
            'ticked' => $l->reconciliation_id === $rec->id,
        ])->values();

        return Inertia::render('Core/Ledger/Reconcile', [
            'rec' => [
                'id' => $rec->id, 'statement_date' => $rec->statement_date->toDateString(), 'statement_balance' => $rec->statement_balance, 'note' => $rec->note,
                'final' => $rec->isFinal(), 'finalized_at' => $rec->finalized_at?->toDateTimeString(), 'by' => $rec->finalizer?->name,
                'bank' => $rec->bankAccount->bank_name.($rec->bankAccount->account_no ? ' · '.$rec->bankAccount->account_no : ''), 'bank_id' => $rec->bank_account_id,
            ],
            'lines' => $lines,
            'summary' => $this->service->summary($rec),
        ]);
    }

    public function save(Request $request, BankReconciliation $rec): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate(['lines' => ['nullable', 'array', 'max:5000'], 'lines.*' => ['integer']]);
        $this->service->tick($rec, $data['lines'] ?? []);

        return back()->with('success', 'Saved.');
    }

    public function finalize(Request $request, BankReconciliation $rec): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate(['lines' => ['nullable', 'array', 'max:5000'], 'lines.*' => ['integer']]);
        // what is on the screen is what gets finalised
        $this->service->tick($rec, $data['lines'] ?? []);
        $this->service->finalize($rec, $request->user());

        return redirect()->route('core.ledger.banks')->with('success', 'Reconciliation finalised.');
    }

    public function discard(Request $request, BankReconciliation $rec): RedirectResponse
    {
        $this->guard($request);
        $this->service->discard($rec);

        return redirect()->route('core.ledger.banks')->with('success', 'Reconciliation discarded.');
    }

    public function history(Request $request, BankAccount $bank): Response
    {
        $this->guard($request);

        return Inertia::render('Core/Ledger/ReconcileHistory', [
            'bank' => ['id' => $bank->id, 'name' => $bank->bank_name.($bank->account_no ? ' · '.$bank->account_no : '')],
            'items' => $bank->reconciliations()->with('finalizer:id,name')->latest('statement_date')->latest('id')->get()->map(fn (BankReconciliation $r) => [
                'id' => $r->id, 'statement_date' => $r->statement_date->toDateString(), 'balance' => $r->statement_balance,
                'final' => $r->isFinal(), 'at' => $r->finalized_at?->toDateTimeString(), 'by' => $r->finalizer?->name, 'note' => $r->note,
            ]),
        ]);
    }
}