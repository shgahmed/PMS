<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Account;
use Modules\Core\Models\BankAccount;
use Modules\Core\Models\Building;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Services\LedgerService;
use Modules\Core\Support\Money;

/** Where the money is: cash in hand, petty cash, mobile banking and the bank accounts; and moving it between them. */
class CashBookController
{
    use ScopesBuildings;

    private const SYSTEM = ['cash', 'petty', 'mobile', 'bank'];

    public function __construct(private readonly LedgerReportService $report, private readonly LedgerService $ledger) {}

    /** @return \Illuminate\Support\Collection<int, Account> */
    public static function liquidAccounts()
    {
        $bankIds = BankAccount::query()->where('is_active', true)->pluck('account_id');

        return Account::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereIn('system_key', self::SYSTEM)->orWhereIn('id', $bankIds))
            ->orderBy('code')->get();
    }

    public function index(Request $request): Response
    {
        $from = $this->date($request->input('from')) ?? today()->startOfMonth();
        $to = $this->date($request->input('to')) ?? today();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $building = (string) $request->input('building_id', '') ?: null;
        $user = $request->user();

        return Inertia::render('Core/Ledger/CashBook', [
            'book' => $this->report->liquidSummary($user, $from, $to, $building, self::liquidAccounts()->pluck('id')->all()),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'building_id' => $building ?? ''],
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($user),
            'can' => ['manage' => $user->can('core.ledger.manage')],
        ]);
    }

    public function transferForm(Request $request): Response
    {
        return Inertia::render('Core/Ledger/Transfer', [
            'accounts' => self::liquidAccounts()->map(fn (Account $a) => $a->only(['id', 'code', 'name', 'name_bn'])),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
            'closedThrough' => $this->ledger->closedThrough()?->toDateString(),
        ]);
    }

    /** Taking cash to the bank, drawing cash from the bank, loading bKash ... is one manual voucher: debit where it goes, credit where it came from. */
    public function transfer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'from_account_id' => ['required', 'integer', 'different:to_account_id'],
            'to_account_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'memo' => ['nullable', 'string', 'max:200'],
        ]);

        $liquid = self::liquidAccounts()->keyBy('id');
        if (! $liquid->has((int) $data['from_account_id']) || ! $liquid->has((int) $data['to_account_id'])) {
            throw ValidationException::withMessages(['from_account_id' => 'Pick money accounts (cash, bank, mobile banking, petty cash).']);
        }
        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } else {
            abort_unless(Building::seesAll($request->user()), 403);
        }

        $from = $liquid[(int) $data['from_account_id']];
        $to = $liquid[(int) $data['to_account_id']];
        $entry = $this->ledger->postManual($data['date'], 'Transfer '.$from->name.' → '.$to->name.($data['memo'] ? ': '.$data['memo'] : ''), [
            ['account_id' => $to->id, 'debit' => Money::fmt(Money::cents($data['amount'])), 'building_id' => $data['building_id'] ?? null],
            ['account_id' => $from->id, 'credit' => Money::fmt(Money::cents($data['amount'])), 'building_id' => $data['building_id'] ?? null],
        ], $request->user());

        return redirect()->route('core.ledger.show', $entry)->with('success', 'Transfer recorded.');
    }

    private function date(mixed $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse((string) $value)->startOfDay() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}