<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Support\AccountCatalog;
use Modules\Core\Support\Money;

/** Read-only views of the books. The person only sees lines of buildings they may see (owner / GM see all, incl. head office). */
class LedgerReportService
{
    /** @return list<int>|null null = no restriction */
    private function visibleIds(User $user): ?array
    {
        return Building::seesAll($user) ? null : Building::query()->visibleTo($user)->pluck('core_buildings.id')->all();
    }

    /** group is a reserved word, so it has to be quoted the way the database wants. */
    private function groupColumn(): string
    {
        return DB::getQueryGrammar()->wrap('a.group');
    }

    /** Dates are compared as "from the start of this day to before the next one", so a stored time of 00:00:00 (SQLite) never drops the last day. */
    private function dayAfter(Carbon $day): string
    {
        return $day->copy()->addDay()->toDateString();
    }

    private function within(Builder $query, Carbon $from, Carbon $to): Builder
    {
        return $query->where('e.date', '>=', $from->toDateString())->where('e.date', '<', $this->dayAfter($to));
    }

    /** Lines joined to their entries, limited to what the person may see and to the chosen building. */
    private function lines(User $user, ?string $building): Builder
    {
        $q = DB::table('core_journal_lines as l')->join('core_journal_entries as e', 'e.id', '=', 'l.entry_id');

        $visible = $this->visibleIds($user);
        if ($visible !== null) {
            $q->whereIn('l.building_id', $visible);
        }
        if ($building === 'head_office') {
            $q->whereNull('l.building_id');
        } elseif ($building !== null && $building !== '') {
            $q->where('l.building_id', (int) $building);
        }

        return $q;
    }

    /**
     * Every account that has something in it, with what it held at the start, what moved, and what it holds at the end.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>, balanced: bool}
     */
    public function trialBalance(User $user, Carbon $from, Carbon $to, ?string $building = null): array
    {
        $f = $from->toDateString();

        $rows = $this->lines($user, $building)
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.date', '<', $this->dayAfter($to))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.name_bn', 'a.type')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.name_bn, a.type,
                sum(case when e.date < ? then l.debit - l.credit else 0 end) as open_net,
                sum(case when e.date >= ? then l.debit else 0 end) as move_debit,
                sum(case when e.date >= ? then l.credit else 0 end) as move_credit', [$f, $f, $f])
            ->get();

        $out = [];
        $sum = ['open_dr' => 0, 'open_cr' => 0, 'move_dr' => 0, 'move_cr' => 0, 'close_dr' => 0, 'close_cr' => 0];

        foreach ($rows as $r) {
            $open = Money::cents($r->open_net);
            $md = Money::cents($r->move_debit);
            $mc = Money::cents($r->move_credit);
            $close = $open + $md - $mc;

            if ($open === 0 && $md === 0 && $mc === 0) {
                continue;
            }

            $cents = [
                'open_dr' => max($open, 0), 'open_cr' => max(-$open, 0),
                'move_dr' => $md, 'move_cr' => $mc,
                'close_dr' => max($close, 0), 'close_cr' => max(-$close, 0),
            ];
            foreach ($cents as $k => $v) {
                $sum[$k] += $v;
            }
            $out[] = ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'name_bn' => $r->name_bn, 'type' => $r->type]
                + array_map(fn ($v) => Money::fmt($v), $cents);
        }

        return [
            'rows' => $out,
            'totals' => array_map(fn ($c) => Money::fmt($c), $sum),
            'balanced' => $sum['open_dr'] === $sum['open_cr'] && $sum['move_dr'] === $sum['move_cr'] && $sum['close_dr'] === $sum['close_cr'],
        ];
    }

    /**
     * One account's story: what it held on $from, every line up to $to with the running balance, and the end.
     * The balance is shown the way the account normally grows (debit for assets and costs, credit for the rest).
     *
     * @return array{opening: string, closing: string, debit: string, credit: string, rows: list<array<string, mixed>>, total: int}
     */
    public function accountLedger(User $user, Account $account, Carbon $from, Carbon $to, ?string $building, int $page, int $perPage = 50): array
    {
        $sign = $account->isDebitNormal() ? 1 : -1;
        $base = fn () => $this->lines($user, $building)->where('l.account_id', $account->id);

        $opening = Money::cents($base()->where('e.date', '<', $from->toDateString())->selectRaw('coalesce(sum(l.debit - l.credit), 0) as n')->value('n')) * $sign;

        $range = fn () => $this->within($base(), $from, $to);
        $totals = $range()->selectRaw('coalesce(sum(l.debit), 0) as d, coalesce(sum(l.credit), 0) as c, count(*) as n')->first();

        $order = fn ($q) => $q->orderBy('e.date')->orderBy('e.id')->orderBy('l.id');

        // the balance carried into this page = opening + every line before it
        $before = $page > 1
            ? $order($range())->limit(($page - 1) * $perPage)->get(['l.debit', 'l.credit'])->sum(fn ($r) => (Money::cents($r->debit) - Money::cents($r->credit)) * $sign)
            : 0;
        $running = $opening + $before;

        $rows = $order($range())->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(['e.id as entry_id', 'e.entry_no', 'e.date', 'e.memo as entry_memo', 'e.kind', 'l.debit', 'l.credit', 'l.memo', 'l.building_id'])
            ->map(function ($r) use (&$running, $sign) {
                $running += (Money::cents($r->debit) - Money::cents($r->credit)) * $sign;

                return [
                    'entry_id' => $r->entry_id, 'entry_no' => $r->entry_no, 'date' => substr($r->date, 0, 10), 'kind' => $r->kind,
                    'memo' => $r->memo ?: $r->entry_memo,
                    'debit' => Money::cents($r->debit) ? Money::fmt(Money::cents($r->debit)) : null,
                    'credit' => Money::cents($r->credit) ? Money::fmt(Money::cents($r->credit)) : null,
                    'balance' => Money::fmt($running),
                ];
            })->all();

        $d = Money::cents($totals->d);
        $c = Money::cents($totals->c);

        return [
            'opening' => Money::fmt($opening), 'closing' => Money::fmt($opening + ($d - $c) * $sign),
            'debit' => Money::fmt($d), 'credit' => Money::fmt($c), 'rows' => $rows, 'total' => (int) $totals->n,
        ];
    }

    /**
     * Income and costs of a period. Capital spending is not here (it is an asset), a discount is taken off the income.
     *
     * @return array{income: array<string, mixed>, expense: array<string, mixed>, net: string, net_cents: int}
     */
    public function profitLoss(User $user, Carbon $from, Carbon $to, ?string $building = null): array
    {
        $rows = $this->lines($user, $building)
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('a.type', ['income', 'expense'])
            ->tap(fn ($q) => $this->within($q, $from, $to))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.name_bn', 'a.type', 'a.group')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.name_bn, a.type, '.$this->groupColumn().', sum(l.debit) as d, sum(l.credit) as c')
            ->get();

        $sections = ['income' => [], 'expense' => []];
        $totals = ['income' => 0, 'expense' => 0];
        foreach ($rows as $r) {
            $cents = $r->type === 'income' ? Money::cents($r->c) - Money::cents($r->d) : Money::cents($r->d) - Money::cents($r->c);
            if ($cents === 0) {
                continue;
            }
            $totals[$r->type] += $cents;
            $sections[$r->type][] = ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'name_bn' => $r->name_bn, 'group' => $r->group, 'amount' => Money::fmt($cents)];
        }

        return [
            'income' => ['rows' => $sections['income'], 'total' => Money::fmt($totals['income'])],
            'expense' => ['rows' => $sections['expense'], 'total' => Money::fmt($totals['expense'])],
            'net' => Money::fmt($totals['income'] - $totals['expense']),
            'net_cents' => $totals['income'] - $totals['expense'],
        ];
    }

    /**
     * Result of each building side by side, head office last. Someone who sees only some buildings gets only those.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function profitByBuilding(User $user, Carbon $from, Carbon $to): array
    {
        $rows = $this->lines($user, null)
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->leftJoin('core_buildings as b', 'b.id', '=', 'l.building_id')
            ->whereIn('a.type', ['income', 'expense'])
            ->tap(fn ($q) => $this->within($q, $from, $to))
            ->groupBy('l.building_id', 'b.name', 'b.code')
            ->selectRaw("l.building_id, b.name, b.code,
                sum(case when a.type = 'income' then l.credit - l.debit else 0 end) as income,
                sum(case when a.type = 'expense' then l.debit - l.credit else 0 end) as expense")
            ->get()
            ->sortBy(fn ($r) => $r->building_id === null ? 'zzzz' : (string) $r->name)->values();

        $sum = ['income' => 0, 'expense' => 0];
        $out = $rows->map(function ($r) use (&$sum) {
            $in = Money::cents($r->income);
            $ex = Money::cents($r->expense);
            $sum['income'] += $in;
            $sum['expense'] += $ex;

            return ['building_id' => $r->building_id, 'name' => $r->name, 'income' => Money::fmt($in), 'expense' => Money::fmt($ex), 'net' => Money::fmt($in - $ex)];
        })->all();

        return [
            'rows' => $out,
            'totals' => ['income' => Money::fmt($sum['income']), 'expense' => Money::fmt($sum['expense']), 'net' => Money::fmt($sum['income'] - $sum['expense'])],
        ];
    }

    /**
     * What we own, what we owe and what is left, on one day. Profit that has not been moved to equity yet is shown as its own lines
     * (earlier years / this year) so that the sheet always adds up.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(User $user, Carbon $on, ?string $building = null): array
    {
        $rows = $this->lines($user, $building)
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.date', '<', $this->dayAfter($on))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.name_bn', 'a.type', 'a.group')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.name_bn, a.type, '.$this->groupColumn().', sum(l.debit - l.credit) as net')
            ->get();

        $yearStart = $on->copy()->startOfYear()->toDateString();
        $profit = $this->lines($user, $building)
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('a.type', ['income', 'expense'])
            ->where('e.date', '<', $this->dayAfter($on))
            ->selectRaw('coalesce(sum(case when e.date < ? then l.credit - l.debit else 0 end), 0) as earlier,
                coalesce(sum(case when e.date >= ? then l.credit - l.debit else 0 end), 0) as this_year', [$yearStart, $yearStart])
            ->first();

        $sections = ['asset' => [], 'liability' => [], 'equity' => []];
        $totals = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        foreach ($rows as $r) {
            if (! isset($sections[$r->type])) {
                continue;
            }
            $cents = Money::cents($r->net) * (AccountCatalog::isDebitNormal($r->type) ? 1 : -1);
            if ($cents === 0) {
                continue;
            }
            $totals[$r->type] += $cents;
            $sections[$r->type][] = ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'name_bn' => $r->name_bn, 'group' => $r->group, 'amount' => Money::fmt($cents)];
        }

        $earlier = Money::cents($profit->earlier);
        $thisYear = Money::cents($profit->this_year);
        $equity = $totals['equity'] + $earlier + $thisYear;
        $right = $totals['liability'] + $equity;

        return [
            'assets' => ['rows' => $sections['asset'], 'total' => Money::fmt($totals['asset'])],
            'liabilities' => ['rows' => $sections['liability'], 'total' => Money::fmt($totals['liability'])],
            'equity' => [
                'rows' => $sections['equity'], 'earlier' => Money::fmt($earlier), 'this_year' => Money::fmt($thisYear),
                'total' => Money::fmt($equity),
            ],
            'liabilities_and_equity' => Money::fmt($right),
            'balanced' => $totals['asset'] === $right,
            'difference' => Money::fmt($totals['asset'] - $right),
        ];
    }

    /**
     * Cash and bank book: for each money account what it held, what came in, what went out, what it holds now.
     *
     * @param  list<int>  $accountIds
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function liquidSummary(User $user, Carbon $from, Carbon $to, ?string $building, array $accountIds): array
    {
        $f = $from->toDateString();
        $rows = $accountIds === [] ? collect() : $this->lines($user, $building)
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.account_id', $accountIds)
            ->where('e.date', '<', $this->dayAfter($to))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.name_bn')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.name_bn,
                sum(case when e.date < ? then l.debit - l.credit else 0 end) as open_net,
                sum(case when e.date >= ? then l.debit else 0 end) as receipts,
                sum(case when e.date >= ? then l.credit else 0 end) as payments', [$f, $f, $f])
            ->get();

        $sum = ['opening' => 0, 'receipts' => 0, 'payments' => 0, 'closing' => 0];
        $out = [];
        foreach ($rows as $r) {
            $open = Money::cents($r->open_net);
            $in = Money::cents($r->receipts);
            $pay = Money::cents($r->payments);
            $close = $open + $in - $pay;
            foreach (['opening' => $open, 'receipts' => $in, 'payments' => $pay, 'closing' => $close] as $k => $v) {
                $sum[$k] += $v;
            }
            $out[] = ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'name_bn' => $r->name_bn,
                'opening' => Money::fmt($open), 'receipts' => Money::fmt($in), 'payments' => Money::fmt($pay), 'closing' => Money::fmt($close)];
        }

        return ['rows' => $out, 'totals' => array_map(fn ($c) => Money::fmt($c), $sum)];
    }

    /** What the books say an account holds on a date (in its normal direction). */
    public function balanceOf(string $systemKey, ?Carbon $on = null, ?User $user = null): int
    {
        $account = Account::query()->where('system_key', $systemKey)->first();

        return $account ? $this->balanceOfAccount($account->id, $on) : 0;
    }

    /** The same by account id, in the account's normal direction. */
    public function balanceOfAccount(int $accountId, ?Carbon $on = null): int
    {
        $account = Account::query()->find($accountId);
        if (! $account) {
            return 0;
        }
        $q = DB::table('core_journal_lines as l')->join('core_journal_entries as e', 'e.id', '=', 'l.entry_id')->where('l.account_id', $account->id);
        if ($on) {
            $q->where('e.date', '<', $this->dayAfter($on));
        }

        return Money::cents($q->selectRaw('coalesce(sum(l.debit - l.credit), 0) as n')->value('n')) * (AccountCatalog::isDebitNormal($account->type) ? 1 : -1);
    }
}
