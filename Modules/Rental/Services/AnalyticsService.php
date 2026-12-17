<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Unit;

/**
 * The deeper numbers behind the home page: twelve months of income and cost, KPI cards that compare this month with
 * the one before, a three-month forecast built from the leases that are really running, vacancy loss, and a
 * building-by-building comparison. Cash basis, like the income/expense report; operating costs only.
 */
class AnalyticsService
{
    public const HISTORY = 12;

    public const FORECAST = 3;

    /** @return array<string, mixed> */
    public function build(User $user, ?int $buildingId, ?Carbon $now = null): array
    {
        $now = ($now ?? today())->copy()->startOfDay();
        $visible = Building::query()->visibleTo($user);

        if ($buildingId) {
            abort_unless((clone $visible)->whereKey($buildingId)->exists(), 403);
        }

        $buildings = $visible->when($buildingId, fn ($q) => $q->whereKey($buildingId))->orderBy('name')->get(['core_buildings.id', 'name']);
        $ids = $buildings->pluck('id')->all();
        $headOffice = Building::seesAll($user) && ! $buildingId;

        $thisMonth = $now->copy()->startOfMonth();
        $first = $thisMonth->copy()->subMonths(self::HISTORY - 1);

        $history = $this->history($ids, $headOffice, $first, $thisMonth);
        $units = $this->units($ids);
        $vacancy = $this->vacancy($ids);
        $collection = $this->collection($ids, $first, $thisMonth);

        $current = $history[$thisMonth->format('Y-m')];
        $before = $history[$thisMonth->copy()->subMonth()->format('Y-m')];

        // efficiency of the last month that is over (this month is still being billed and paid)
        $lastFull = $collection[$thisMonth->copy()->subMonth()->format('Y-m')] ?? null;

        $occupied = array_sum(array_column($units, 'occupied'));
        $rentable = array_sum(array_column($units, 'rentable'));
        $leases = $this->activeLeases($ids);
        $activeRent = (int) $leases->sum(fn (Lease $l) => Money::cents($l->rent));

        return [
            'month' => $thisMonth->format('Y-m'),
            'kpi' => [
                'income' => $this->kpi($current['income'], $before['income']),
                'expense' => $this->kpi($current['expense'], $before['expense']),
                'net' => $this->kpi($current['income'] - $current['expense'], $before['income'] - $before['expense']),
                'occupancy' => $rentable > 0 ? round($occupied * 100 / $rentable, 1) : null,
                'efficiency' => ($lastFull && $lastFull['billed'] > 0) ? round($lastFull['paid'] * 100 / $lastFull['billed'], 1) : null,
                'vacancy_loss' => Money::fmt($vacancy['total']),
                'vacant_units' => $vacancy['units'],
                'avg_rent' => $leases->isNotEmpty() ? Money::fmt((int) round($activeRent / $leases->count())) : null,
                'expense_ratio' => $current['income'] > 0 ? round($current['expense'] * 100 / $current['income'], 1) : null,
                'outstanding' => Money::fmt(Money::cents(Bill::query()->whereIn('building_id', $ids)->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->sum('balance'))),
                'contract_rent' => Money::fmt($activeRent),
            ],
            'trend' => collect($history)->map(fn ($m, $k) => [
                'month' => $k, 'income' => Money::fmt($m['income']), 'expense' => Money::fmt($m['expense']), 'net' => Money::fmt($m['income'] - $m['expense']),
            ])->values()->all(),
            'forecast' => $this->forecast($ids, $history, $collection, $thisMonth),
            'vacancy' => $vacancy['rows'],
            'compare' => $this->compare($buildings, $ids, $units, $thisMonth),
        ];
    }

    /** @return array{value: string, change: float|null} the figure and how much it moved against the month before, in percent */
    private function kpi(int $now, int $before): array
    {
        return ['value' => Money::fmt($now), 'change' => $before != 0 ? round(($now - $before) * 100 / abs($before), 1) : null];
    }

    /**
     * Money in and operating money out for each of the months, oldest first.
     *
     * @param  list<int>  $ids
     * @return array<string, array{income: int, expense: int}>
     */
    private function history(array $ids, bool $headOffice, Carbon $first, Carbon $last): array
    {
        $months = [];
        for ($m = $first->copy(); $m <= $last; $m->addMonth()) {
            $months[$m->format('Y-m')] = ['income' => 0, 'expense' => 0];
        }
        $from = $first->toDateString();
        $to = $last->copy()->endOfMonth()->toDateString();

        foreach (Payment::query()->whereIn('building_id', $ids)->where('status', 'received')->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['date', 'amount']) as $p) {
            $months[$p->date->format('Y-m')]['income'] += Money::cents($p->amount);
        }
        foreach (OtherIncome::query()->whereIn('building_id', $ids)->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['date', 'amount']) as $o) {
            $months[$o->date->format('Y-m')]['income'] += Money::cents($o->amount);
        }

        $expenses = Expense::query()->with('category:id,type')->where('status', 'approved')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->where(function ($q) use ($ids, $headOffice) {
                $q->whereIn('building_id', $ids);
                if ($headOffice) {
                    $q->orWhereNull('building_id');
                }
            })->get(['date', 'amount', 'category_id']);
        foreach ($expenses as $e) {
            if ($e->category?->type === 'operating') {
                $months[$e->date->format('Y-m')]['expense'] += Money::cents($e->amount);
            }
        }

        return $months;
    }

    /**
     * Billed against paid for each billing month.
     *
     * @param  list<int>  $ids
     * @return array<string, array{billed: int, paid: int}>
     */
    private function collection(array $ids, Carbon $first, Carbon $last): array
    {
        $out = [];
        foreach (Bill::query()->whereIn('building_id', $ids)->whereIn('status', ['issued', 'partial', 'paid'])
            ->where('billing_month', '>=', $first->format('Y-m'))->where('billing_month', '<=', $last->format('Y-m'))
            ->selectRaw('billing_month, sum(total) as billed, sum(paid_amount) as paid')->groupBy('billing_month')->get() as $r) {
            $out[$r->billing_month] = ['billed' => Money::cents($r->billed), 'paid' => Money::cents($r->paid)];
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{total: int, occupied: int, rentable: int, units: int}>
     */
    private function units(array $ids): array
    {
        $out = [];
        foreach (Unit::query()->whereIn('building_id', $ids)->get(['building_id', 'status']) as $u) {
            $row = $out[$u->building_id] ?? ['total' => 0, 'occupied' => 0, 'rentable' => 0, 'units' => 0];
            $row['total']++;
            $row['units']++;
            $row['occupied'] += $u->status === 'occupied' ? 1 : 0;
            $row['rentable'] += $u->status === 'owner_occupied' ? 0 : 1;
            $out[$u->building_id] = $row;
        }

        return $out;
    }

    /**
     * What the empty units would bring in a month and how long each has been empty (days since the last lease ended).
     *
     * @param  list<int>  $ids
     * @return array{total: int, units: int, rows: list<array<string, mixed>>}
     */
    private function vacancy(array $ids): array
    {
        $vacant = Unit::query()->whereIn('building_id', $ids)->where('status', 'vacant')->with('building:id,name')->get(['id', 'building_id', 'unit_no', 'base_rent']);
        $lastEnd = Lease::query()->whereIn('unit_id', $vacant->pluck('id'))->selectRaw('unit_id, max(end_date) as ended')->groupBy('unit_id')->pluck('ended', 'unit_id');

        $rows = $vacant->map(function (Unit $u) use ($lastEnd) {
            $ended = isset($lastEnd[$u->id]) ? Carbon::parse($lastEnd[$u->id]) : null;

            return [
                'id' => $u->id, 'building' => $u->building?->name, 'unit_no' => $u->unit_no,
                'rent' => Money::fmt(Money::cents($u->base_rent)),
                'rent_cents' => Money::cents($u->base_rent),
                'days' => ($ended && $ended->lte(today())) ? (int) $ended->diffInDays(today()) : null,
            ];
        })->sortByDesc('rent_cents')->values();

        return [
            'total' => (int) $rows->sum('rent_cents'),
            'units' => $rows->count(),
            'rows' => $rows->take(10)->map(fn ($r) => collect($r)->except('rent_cents')->all())->all(),
        ];
    }

    /**
     * Leases that are running now.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Lease>
     */
    private function activeLeases(array $ids): Collection
    {
        return Lease::query()->whereIn('building_id', $ids)->where('status', 'active')->get(['id', 'building_id', 'rent', 'start_date', 'end_date']);
    }

    /**
     * The next months: the rent of the leases that still run in each month (a lease that ends is dropped, one that
     * has not started is added) times the share that has really been collected lately, against the usual cost.
     *
     * @param  list<int>  $ids
     * @param  array<string, array{income: int, expense: int}>  $history
     * @param  array<string, array{billed: int, paid: int}>  $collection
     * @return array{rows: list<array<string, mixed>>, efficiency: float, basis: array<string, mixed>}
     */
    private function forecast(array $ids, array $history, array $collection, Carbon $thisMonth): array
    {
        // collection share: the last six finished months, a month with nothing billed does not count
        $billed = $paid = 0;
        for ($i = 1; $i <= 6; $i++) {
            $c = $collection[$thisMonth->copy()->subMonths($i)->format('Y-m')] ?? null;
            $billed += $c['billed'] ?? 0;
            $paid += $c['paid'] ?? 0;
        }
        $efficiency = $billed > 0 ? min(1.0, $paid / $billed) : 1.0;

        // usual cost: the average of the last three finished months
        $costs = [];
        for ($i = 1; $i <= 3; $i++) {
            $costs[] = $history[$thisMonth->copy()->subMonths($i)->format('Y-m')]['expense'];
        }
        $usualCost = (int) round(array_sum($costs) / count($costs));

        $leases = Lease::query()->whereIn('building_id', $ids)->where('status', 'active')->get(['id', 'rent', 'start_date', 'end_date']);

        $rows = [];
        for ($i = 1; $i <= self::FORECAST; $i++) {
            $m = $thisMonth->copy()->addMonths($i);
            $start = $m->copy()->startOfMonth();
            $end = $m->copy()->endOfMonth();
            $running = $leases->filter(fn (Lease $l) => $l->start_date->lte($end) && $l->end_date->gte($start));
            $contract = (int) $running->sum(fn (Lease $l) => Money::cents($l->rent));
            $income = (int) round($contract * $efficiency);

            $rows[] = [
                'month' => $m->format('Y-m'),
                'leases' => $running->count(),
                'contract' => Money::fmt($contract),
                'income' => Money::fmt($income),
                'expense' => Money::fmt($usualCost),
                'net' => Money::fmt($income - $usualCost),
            ];
        }

        return ['rows' => $rows, 'efficiency' => round($efficiency * 100, 1), 'basis' => ['cost' => Money::fmt($usualCost), 'has_history' => $billed > 0]];
    }

    /**
     * One line for every building, this month.
     *
     * @param  Collection<int, Building>  $buildings
     * @param  list<int>  $ids
     * @param  array<int, array{total: int, occupied: int, rentable: int, units: int}>  $units
     * @return list<array<string, mixed>>
     */
    private function compare(Collection $buildings, array $ids, array $units, Carbon $month): array
    {
        $from = $month->toDateString();
        $to = $month->copy()->endOfMonth()->toDateString();
        $by = fn ($q, string $col = 'amount') => $q->selectRaw("building_id, sum($col) as s")->groupBy('building_id')->pluck('s', 'building_id');

        $rent = $by(Payment::query()->whereIn('building_id', $ids)->where('status', 'received')->whereDate('date', '>=', $from)->whereDate('date', '<=', $to));
        $other = $by(OtherIncome::query()->whereIn('building_id', $ids)->whereDate('date', '>=', $from)->whereDate('date', '<=', $to));
        $billed = $by(Bill::query()->whereIn('building_id', $ids)->whereIn('status', ['issued', 'partial', 'paid'])->where('billing_month', $month->format('Y-m')), 'total');
        $paid = $by(Bill::query()->whereIn('building_id', $ids)->whereIn('status', ['issued', 'partial', 'paid'])->where('billing_month', $month->format('Y-m')), 'paid_amount');
        $due = $by(Bill::query()->whereIn('building_id', $ids)->whereIn('status', Bill::OPEN)->where('balance', '>', 0), 'balance');
        $cost = $by(Expense::query()->join('core_expense_categories as c', 'c.id', '=', 'core_expenses.category_id')
            ->where('core_expenses.status', 'approved')->where('c.type', 'operating')
            ->whereIn('core_expenses.building_id', $ids)
            ->whereDate('core_expenses.date', '>=', $from)->whereDate('core_expenses.date', '<=', $to), 'core_expenses.amount');
        $loss = Unit::query()->whereIn('building_id', $ids)->where('status', 'vacant')->selectRaw('building_id, sum(base_rent) as s')->groupBy('building_id')->pluck('s', 'building_id');

        return $buildings->map(function ($b) use ($units, $rent, $other, $billed, $paid, $due, $cost, $loss) {
            $u = $units[$b->id] ?? ['total' => 0, 'occupied' => 0, 'rentable' => 0, 'units' => 0];
            $income = Money::cents($rent[$b->id] ?? 0) + Money::cents($other[$b->id] ?? 0);
            $expense = Money::cents($cost[$b->id] ?? 0);
            $bill = Money::cents($billed[$b->id] ?? 0);

            return [
                'id' => $b->id, 'name' => $b->name,
                'units' => $u['total'], 'occupied' => $u['occupied'],
                'occupancy' => $u['rentable'] > 0 ? round($u['occupied'] * 100 / $u['rentable'], 1) : null,
                'income' => Money::fmt($income), 'expense' => Money::fmt($expense), 'net' => Money::fmt($income - $expense),
                'efficiency' => $bill > 0 ? round(Money::cents($paid[$b->id] ?? 0) * 100 / $bill, 1) : null,
                'outstanding' => Money::fmt(Money::cents($due[$b->id] ?? 0)),
                'vacancy_loss' => Money::fmt(Money::cents($loss[$b->id] ?? 0)),
                'income_per_unit' => $u['occupied'] > 0 ? Money::fmt((int) round($income / $u['occupied'])) : null,
                'cost_per_unit' => $u['total'] > 0 ? Money::fmt((int) round($expense / $u['total'])) : null,
            ];
        })->values()->all();
    }
}
