<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\LedgerClose;
use Modules\Core\Services\LedgerRegistry;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Services\LedgerService;
use Modules\Core\Support\Money;

/** Reading the books: trial balance, one account's ledger, the journal. */
class LedgerController
{
    use ScopesBuildings;

    public function __construct(private readonly LedgerReportService $report, private readonly LedgerService $ledger) {}

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(Request $request): array
    {
        $from = $this->date($request->input('from')) ?? today()->startOfYear();
        $to = $this->date($request->input('to')) ?? today();

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    private function date(mixed $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse((string) $value)->startOfDay() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function building(Request $request): ?string
    {
        $b = (string) $request->input('building_id', '');

        return $b === '' ? null : $b;
    }

    private function buildingOptions(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
        ];
    }

    public function trial(Request $request): Response
    {
        [$from, $to] = $this->period($request);
        $building = $this->building($request);
        $user = $request->user();

        return Inertia::render('Core/Ledger/Trial', [
            'trial' => $this->report->trialBalance($user, $from, $to, $building),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'building_id' => $building ?? ''],
            // the books-versus-records check covers everything, so only someone who sees everything is shown it
            'checks' => Building::seesAll($user) ? collect(app(LedgerRegistry::class)->checks())->map(fn ($c) => [
                'key' => $c['key'], 'label' => $c['label'], 'books' => Money::fmt($c['books']), 'records' => Money::fmt($c['records']),
                'ok' => $c['books'] === $c['records'], 'diff' => Money::fmt($c['books'] - $c['records']),
            ])->all() : [],
            'closedThrough' => LedgerClose::latestThrough()?->toDateString(),
            'enabled' => $this->ledger->enabled(),
            'can' => ['manage' => $user->can('core.ledger.manage'), 'close' => $user->can('core.ledger.close')],
        ] + $this->buildingOptions($request));
    }

    public function account(Request $request, Account $account): Response
    {
        [$from, $to] = $this->period($request);
        $building = $this->building($request);
        $page = max(1, $request->integer('page', 1));
        $data = $this->report->accountLedger($request->user(), $account, $from, $to, $building, $page, 50);

        return Inertia::render('Core/Ledger/Account', [
            'account' => $account->only(['id', 'code', 'name', 'name_bn', 'type', 'group']),
            'ledger' => $data,
            'page' => $page,
            'pages' => max(1, (int) ceil($data['total'] / 50)),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'building_id' => $building ?? ''],
        ] + $this->buildingOptions($request));
    }

    public function journal(Request $request): Response
    {
        $user = $request->user();
        $visible = Building::seesAll($user) ? null : Building::query()->visibleTo($user)->pluck('core_buildings.id')->all();

        $entries = JournalEntry::query()
            ->withSum('lines as total_debit', 'debit')
            ->when($visible !== null, fn ($q) => $q->whereHas('lines', fn ($l) => $l->whereIn('building_id', $visible)))
            ->when($request->string('kind')->toString(), fn ($q, $k) => $q->where('kind', $k))
            ->when($this->date($request->input('from')), fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($this->date($request->input('to')), fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($request->integer('account_id'), fn ($q, $id) => $q->whereHas('lines', fn ($l) => $l->where('account_id', $id)))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('entry_no', 'like', "%{$s}%")->orWhere('memo', 'like', "%{$s}%")))
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(30)->withQueryString()
            ->through(fn (JournalEntry $e) => [
                'id' => $e->id, 'entry_no' => $e->entry_no, 'date' => $e->date->toDateString(), 'memo' => $e->memo, 'kind' => $e->kind,
                'amount' => Money::fmt(Money::cents($e->total_debit)), 'cancelled' => (bool) $e->reversed_by_id,
                'moved' => $e->original_date?->toDateString(),
            ]);

        return Inertia::render('Core/Ledger/Journal', [
            'entries' => $entries,
            'filters' => $request->only('kind', 'from', 'to', 'account_id', 'search'),
            'kinds' => JournalEntry::KINDS,
            'accounts' => Account::query()->orderBy('code')->get(['id', 'code', 'name', 'name_bn']),
            'can' => ['manage' => $user->can('core.ledger.manage')],
        ]);
    }

    public function show(Request $request, JournalEntry $entry): Response
    {
        $user = $request->user();
        $visible = Building::seesAll($user) ? null : Building::query()->visibleTo($user)->pluck('core_buildings.id')->all();

        $entry->load(['lines.account:id,code,name,name_bn', 'lines.building:id,name', 'reverses:id,entry_no', 'reversedBy:id,entry_no', 'creator:id,name']);
        $lines = $entry->lines->filter(fn ($l) => $visible === null || in_array($l->building_id, $visible, true));
        abort_if($lines->isEmpty(), 403);

        return Inertia::render('Core/Ledger/Show', [
            'entry' => [
                'id' => $entry->id, 'entry_no' => $entry->entry_no, 'date' => $entry->date->toDateString(), 'memo' => $entry->memo, 'kind' => $entry->kind,
                'moved' => $entry->original_date?->toDateString(), 'by' => $entry->creator?->name,
                'reverses' => $entry->reverses ? ['id' => $entry->reverses->id, 'entry_no' => $entry->reverses->entry_no] : null,
                'reversed_by' => $entry->reversedBy ? ['id' => $entry->reversedBy->id, 'entry_no' => $entry->reversedBy->entry_no] : null,
                'source' => $entry->source_type,
            ],
            'lines' => $lines->values()->map(fn ($l) => [
                'account_id' => $l->account_id, 'code' => $l->account?->code, 'account' => $l->account?->name, 'account_bn' => $l->account?->name_bn,
                'building' => $l->building?->name, 'memo' => $l->memo,
                'debit' => Money::cents($l->debit) ? Money::fmt(Money::cents($l->debit)) : null,
                'credit' => Money::cents($l->credit) ? Money::fmt(Money::cents($l->credit)) : null,
            ]),
            'partial' => $visible !== null && $lines->count() !== $entry->lines->count(),
            // a program-made entry is cancelled by fixing its record, not by hand
            'canReverse' => $user->can('core.ledger.manage') && in_array($entry->kind, ['manual', 'opening'], true) && ! $entry->reversed_by_id && $visible === null,
        ]);
    }
}