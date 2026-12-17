<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\LedgerClose;
use Modules\Core\Services\LedgerService;

/** Closing a month so that what was reported stays as reported. */
class LedgerPeriodController
{
    public function __construct(private readonly LedgerService $ledger) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Core/Ledger/Periods', [
            'closedThrough' => LedgerClose::latestThrough()?->toDateString(),
            'log' => LedgerClose::query()->with('decider:id,name')->latest('id')->limit(50)->get()->map(fn (LedgerClose $c) => [
                'id' => $c->id, 'closed_through' => $c->closed_through?->toDateString(), 'note' => $c->note,
                'by' => $c->decider?->name, 'at' => $c->created_at?->toDateTimeString(),
            ]),
            'can' => ['close' => $request->user()->can('core.ledger.close'), 'reopen' => $request->user()->can('core.ledger.reopen')],
        ]);
    }

    public function close(Request $request): RedirectResponse
    {
        $data = $request->validate(['closed_through' => ['required', 'date'], 'note' => ['nullable', 'string', 'max:250']]);
        $this->ledger->close($data['closed_through'], $data['note'] ?? null, $request->user());

        return back()->with('success', 'The books are closed.');
    }

    public function reopen(Request $request): RedirectResponse
    {
        $data = $request->validate(['closed_through' => ['nullable', 'date'], 'note' => ['required', 'string', 'max:250']]);
        $this->ledger->reopen($data['closed_through'] ?? null, $data['note'], $request->user());

        return back()->with('success', 'The books are open again.');
    }
}