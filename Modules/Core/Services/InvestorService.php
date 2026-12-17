<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Models\Investor;
use Modules\Core\Models\InvestorShare;
use Modules\Core\Support\Money;

/** Who owns how much of which building, and what their part of the building earned. */
class InvestorService
{
    /**
     * Replace the shares of an investor. A building can never be given away for more than 100 % in all.
     *
     * @param  list<array{building_id: int|string, share_percent: int|float|string}>  $rows
     */
    public function saveShares(Investor $investor, array $rows): void
    {
        $seen = [];
        $clean = [];
        foreach ($rows as $i => $r) {
            $building = (int) ($r['building_id'] ?? 0);
            $percent = round((float) ($r['share_percent'] ?? 0), 2);
            if ($building === 0 && $percent === 0.0) {
                continue;
            }
            if (isset($seen[$building])) {
                throw ValidationException::withMessages(["shares.$i.building_id" => 'A building can be listed only once.']);
            }
            if ($percent <= 0 || $percent > 100) {
                throw ValidationException::withMessages(["shares.$i.share_percent" => 'The share must be more than 0 and at most 100.']);
            }
            $seen[$building] = true;
            $clean[$building] = $percent;
        }

        DB::transaction(function () use ($investor, $clean) {
            foreach ($clean as $building => $percent) {
                $others = (float) InvestorShare::query()->where('building_id', $building)->where('investor_id', '!=', $investor->id)->lockForUpdate()->sum('share_percent');
                if ($others + $percent > 100.0001) {
                    $name = Building::query()->whereKey($building)->value('name') ?? "#$building";
                    throw ValidationException::withMessages(['shares' => "$name would be shared for more than 100 % (".number_format($others, 2).' % is already given to others).']);
                }
            }

            $investor->shares()->whereNotIn('building_id', array_keys($clean))->delete();
            foreach ($clean as $building => $percent) {
                $investor->shares()->updateOrCreate(['building_id' => $building], ['share_percent' => $percent]);
            }
        });
    }

    /**
     * The statement of one investor for a period: for every building he holds, what the building earned and spent
     * (from the books) and his part of it. Amounts in the result are plain strings with two decimals.
     *
     * @return array{buildings: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function statement(Investor $investor, Carbon $from, Carbon $to): array
    {
        $shares = $investor->shares()->with('building:id,name,code')->get()->sortBy(fn ($s) => $s->building?->name)->values();
        $ids = $shares->pluck('building_id')->all();

        $lines = $ids === [] ? collect() : DB::table('core_journal_lines as l')
            ->join('core_journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->join('core_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.building_id', $ids)
            ->whereIn('a.type', ['income', 'expense'])
            ->where('e.date', '>=', $from->toDateString())
            ->where('e.date', '<', $to->copy()->addDay()->toDateString())
            ->groupBy('l.building_id', 'a.id', 'a.code', 'a.name', 'a.name_bn', 'a.type')
            ->orderBy('a.code')
            ->selectRaw('l.building_id, a.code, a.name, a.name_bn, a.type, sum(l.debit) as d, sum(l.credit) as c')
            ->get()->groupBy('building_id');

        $tot = ['income' => 0, 'expense' => 0, 'my_income' => 0, 'my_expense' => 0];
        $out = [];

        foreach ($shares as $s) {
            $basis = (int) round((float) $s->share_percent * 100);   // 2 decimals of a percent
            $mine = fn (int $cents) => intdiv($cents * $basis + ($cents >= 0 ? 5000 : -5000), 10000);
            $b = ['income' => 0, 'expense' => 0, 'income_lines' => [], 'expense_lines' => []];

            foreach ($lines->get($s->building_id, collect()) as $r) {
                $isIncome = $r->type === 'income';
                $cents = $isIncome ? Money::cents($r->c) - Money::cents($r->d) : Money::cents($r->d) - Money::cents($r->c);
                if ($cents === 0) {
                    continue;
                }
                $key = $isIncome ? 'income' : 'expense';
                $b[$key] += $cents;
                $b[$key.'_lines'][] = ['code' => $r->code, 'name' => $r->name, 'name_bn' => $r->name_bn, 'amount' => Money::fmt($cents), 'mine' => Money::fmt($mine($cents))];
            }

            $myIncome = $mine($b['income']);
            $myExpense = $mine($b['expense']);
            $tot['income'] += $b['income'];
            $tot['expense'] += $b['expense'];
            $tot['my_income'] += $myIncome;
            $tot['my_expense'] += $myExpense;

            $out[] = [
                'building_id' => $s->building_id, 'name' => $s->building?->name, 'code' => $s->building?->code, 'share' => (string) $s->share_percent,
                'income' => Money::fmt($b['income']), 'expense' => Money::fmt($b['expense']), 'net' => Money::fmt($b['income'] - $b['expense']),
                'my_income' => Money::fmt($myIncome), 'my_expense' => Money::fmt($myExpense), 'my_net' => Money::fmt($myIncome - $myExpense),
                'income_lines' => $b['income_lines'], 'expense_lines' => $b['expense_lines'],
            ];
        }

        return [
            'buildings' => $out,
            'totals' => [
                'income' => Money::fmt($tot['income']), 'expense' => Money::fmt($tot['expense']), 'net' => Money::fmt($tot['income'] - $tot['expense']),
                'my_income' => Money::fmt($tot['my_income']), 'my_expense' => Money::fmt($tot['my_expense']), 'my_net' => Money::fmt($tot['my_income'] - $tot['my_expense']),
            ],
        ];
    }

    /** The first and last day of a "year + month (or whole year)" choice. @return array{0: Carbon, 1: Carbon} */
    public function period(int $year, ?int $month): array
    {
        $from = Carbon::create($year, $month ?? 1, 1)->startOfDay();

        return [$from, $month ? $from->copy()->endOfMonth()->startOfDay() : Carbon::create($year, 12, 31)->startOfDay()];
    }
}