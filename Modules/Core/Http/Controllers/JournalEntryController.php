<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Services\LedgerService;

/** A person's own journal voucher, and cancelling one. */
class JournalEntryController
{
    public function __construct(private readonly LedgerService $ledger) {}

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Ledger/JournalForm', [
            'accounts' => Account::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'name_bn', 'type']),
            'buildings' => Building::query()->visibleTo($request->user())->orderBy('name')->get(['core_buildings.id', 'name']),
            'closedThrough' => $this->ledger->closedThrough()?->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'memo' => ['nullable', 'string', 'max:250'],
            'lines' => ['required', 'array', 'min:2', 'max:40'],
            'lines.*.account_id' => ['required', 'integer', 'exists:core_accounts,id'],
            'lines.*.building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.memo' => ['nullable', 'string', 'max:250'],
        ]);

        // a person who only sees some buildings may only post to those
        foreach ($data['lines'] as $i => $l) {
            if (! empty($l['building_id'])) {
                abort_unless(Building::query()->visibleTo($request->user())->whereKey($l['building_id'])->exists(), 403);
            } elseif (! Building::seesAll($request->user())) {
                abort(403);
            }
        }

        $entry = $this->ledger->postManual($data['date'], $data['memo'] ?? null, $data['lines'], $request->user());

        return redirect()->route('core.ledger.show', $entry)->with('success', "Entry {$entry->entry_no} posted.");
    }

    public function reverse(Request $request, JournalEntry $entry): RedirectResponse
    {
        abort_unless(in_array($entry->kind, ['manual', 'opening'], true) && Building::seesAll($request->user()), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);

        $mirror = $this->ledger->reverse($entry, $data['reason'], $request->user());

        return redirect()->route('core.ledger.show', $mirror)->with('success', 'The entry was cancelled with a mirror entry.');
    }
}