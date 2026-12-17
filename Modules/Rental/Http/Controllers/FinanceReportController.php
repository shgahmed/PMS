<?php

namespace Modules\Rental\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Support\Money;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Payment;

/**
 * Income vs expense per building (cash basis).
 *   income   = rent payments received (not reversed) + other income
 *   expense  = approved expenses; "operating" ones reduce profit, "capital" ones are shown apart
 */
class FinanceReportController
{
    use ScopesBuildings;

    public function incomeExpense(Request $request): Response
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = Carbon::parse($request->input('from', now()->startOfMonth()->toDateString()))->startOfDay();
        $to = Carbon::parse($request->input('to', now()->endOfMonth()->toDateString()))->startOfDay();

        $buildings = $this->visibleBuildings($request)
            ->when($request->integer('building_id'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('name')->get(['core_buildings.id', 'name']);
        $ids = $buildings->pluck('id');
        $includeHeadOffice = Building::seesAll($request->user()) && ! $request->integer('building_id');

        // --- per building ---------------------------------------------------
        $billed = Bill::whereIn('building_id', $ids)->whereIn('status', ['issued', 'partial', 'paid'])
            ->whereBetween('billing_month', [$from->format('Y-m'), $to->format('Y-m')])
            ->selectRaw('building_id, SUM(total) as s')->groupBy('building_id')->pluck('s', 'building_id');

        $rent = Payment::whereIn('building_id', $ids)->where('status', 'received')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('building_id, SUM(amount) as s')->groupBy('building_id')->pluck('s', 'building_id');

        $other = OtherIncome::whereIn('building_id', $ids)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('building_id, SUM(amount) as s')->groupBy('building_id')->pluck('s', 'building_id');

        $expenseRows = Expense::query()->join('core_expense_categories as c', 'c.id', '=', 'core_expenses.category_id')
            ->where('core_expenses.status', 'approved')
            ->whereDate('core_expenses.date', '>=', $from->toDateString())->whereDate('core_expenses.date', '<=', $to->toDateString())
            ->where(function ($q) use ($ids, $includeHeadOffice) {
                $q->whereIn('core_expenses.building_id', $ids);
                if ($includeHeadOffice) {
                    $q->orWhereNull('core_expenses.building_id');
                }
            })
            ->selectRaw('core_expenses.building_id, c.type, SUM(core_expenses.amount) as s')
            ->groupBy('core_expenses.building_id', 'c.type')->get();

        $operating = $expenseRows->where('type', 'operating')->pluck('s', 'building_id');
        $capital = $expenseRows->where('type', 'capital')->pluck('s', 'building_id');

        $line = function (?int $buildingId, string $name) use ($billed, $rent, $other, $operating, $capital): array {
            $key = $buildingId ?? '';
            $r = Money::cents($rent[$key] ?? 0);
            $o = Money::cents($other[$key] ?? 0);
            $op = Money::cents($operating[$key] ?? 0);

            return [
                'building_id' => $buildingId, 'name' => $name,
                'billed' => Money::fmt(Money::cents($billed[$key] ?? 0)),
                'rent' => Money::fmt($r), 'other' => Money::fmt($o), 'income' => Money::fmt($r + $o),
                'operating' => Money::fmt($op), 'net' => Money::fmt($r + $o - $op),
                'capital' => Money::fmt(Money::cents($capital[$key] ?? 0)),
            ];
        };

        $rows = $buildings->map(fn ($b) => $line($b->id, $b->name))->values();
        if ($includeHeadOffice) {
            $rows->push($line(null, ''));
        }

        $totals = [];
        foreach (['billed', 'rent', 'other', 'income', 'operating', 'net', 'capital'] as $k) {
            $totals[$k] = Money::fmt($rows->sum(fn ($r) => Money::cents($r[$k])));
        }

        // --- by category ----------------------------------------------------
        $categories = Expense::query()->join('core_expense_categories as c', 'c.id', '=', 'core_expenses.category_id')
            ->where('core_expenses.status', 'approved')
            ->whereDate('core_expenses.date', '>=', $from->toDateString())->whereDate('core_expenses.date', '<=', $to->toDateString())
            ->where(function ($q) use ($ids, $includeHeadOffice) {
                $q->whereIn('core_expenses.building_id', $ids);
                if ($includeHeadOffice) {
                    $q->orWhereNull('core_expenses.building_id');
                }
            })
            ->selectRaw('c.name, c.name_bn, c.type, SUM(core_expenses.amount) as total, COUNT(*) as n')
            ->groupBy('c.id', 'c.name', 'c.name_bn', 'c.type')->orderByDesc('total')->get()
            ->map(fn ($r) => ['name' => $r->name, 'name_bn' => $r->name_bn, 'type' => $r->type, 'total' => Money::fmt(Money::cents($r->total)), 'count' => $r->n]);

        return Inertia::render('Rental/Reports/IncomeExpense', [
            'rows' => $rows,
            'totals' => $totals,
            'categories' => $categories,
            'monthly' => $this->monthly($ids, $includeHeadOffice, $from->year),
            'year' => $from->year,
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'building_id' => $request->input('building_id', '')],
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
        ]);
    }

    /** Twelve-month summary of the calendar year of the "from" date. */
    private function monthly(Collection $ids, bool $includeHeadOffice, int $year): array
    {
        $range = [Carbon::create($year)->startOfYear()->toDateString(), Carbon::create($year)->endOfYear()->toDateString()];
        $months = array_fill(1, 12, ['income' => 0, 'operating' => 0, 'capital' => 0]);

        foreach (Payment::whereIn('building_id', $ids)->where('status', 'received')->whereDate('date', '>=', $range[0])->whereDate('date', '<=', $range[1])->get(['date', 'amount']) as $p) {
            $months[$p->date->month]['income'] += Money::cents($p->amount);
        }
        foreach (OtherIncome::whereIn('building_id', $ids)->whereDate('date', '>=', $range[0])->whereDate('date', '<=', $range[1])->get(['date', 'amount']) as $i) {
            $months[$i->date->month]['income'] += Money::cents($i->amount);
        }

        $expenses = Expense::query()->with('category:id,type')->where('status', 'approved')->whereDate('date', '>=', $range[0])->whereDate('date', '<=', $range[1])
            ->where(function ($q) use ($ids, $includeHeadOffice) {
                $q->whereIn('building_id', $ids);
                if ($includeHeadOffice) {
                    $q->orWhereNull('building_id');
                }
            })->get(['date', 'amount', 'category_id']);

        foreach ($expenses as $e) {
            $months[$e->date->month][$e->category->type === 'capital' ? 'capital' : 'operating'] += Money::cents($e->amount);
        }

        return collect($months)->map(fn ($m, $n) => [
            'month' => $n,
            'income' => Money::fmt($m['income']),
            'operating' => Money::fmt($m['operating']),
            'net' => Money::fmt($m['income'] - $m['operating']),
            'capital' => Money::fmt($m['capital']),
        ])->values()->all();
    }
}
