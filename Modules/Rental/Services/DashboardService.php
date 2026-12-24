<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\Store;
use Modules\Core\Support\Money;
use Modules\Core\Models\Approval;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\VendorContract;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\MaintenanceSchedule;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\TaskInstance;
use Modules\Rental\Models\Unit;

/**
 * Numbers for the home page. Every block is only filled in when the user has the permission for it,
 * so nothing a person may not see is ever sent to the browser.
 */
class DashboardService
{
    public function __construct(private readonly TaskService $tasks) {}

    /** @return array<string, mixed> */
    public function forUser(User $user): array
    {
        $buildings = Building::query()->visibleTo($user)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']);
        $ids = $buildings->pluck('id');
        $today = today();
        $month = $today->format('Y-m');
        $monthStart = $today->copy()->startOfMonth()->toDateString();
        $monthEnd = $today->copy()->endOfMonth()->toDateString();
        $can = fn (string $p) => $user->can($p);

        $units = $can('rental.units.view') ? $this->units($ids) : null;
        $own = fn ($query) => \Modules\Rental\Support\CustomerAccess::constrain($query, $user);
        $billed = $can('rental.bills.view') ? $this->sumByBuilding($own(Bill::whereIn('building_id', $ids))->whereIn('status', ['issued', 'partial', 'paid'])->where('billing_month', $month), 'total') : null;
        $collected = $can('rental.payments.view') ? $this->sumByBuilding($own(Payment::whereIn('building_id', $ids))->where('status', 'received')->whereDate('date', '>=', $monthStart)->whereDate('date', '<=', $monthEnd), 'amount') : null;
        $due = $can('rental.due.view') ? $this->sumByBuilding($own(Bill::whereIn('building_id', $ids))->whereIn('status', Bill::OPEN)->where('balance', '>', 0), 'balance') : null;
        $overdue = $can('rental.due.view') ? $this->sumByBuilding($own(Bill::whereIn('building_id', $ids))->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->whereDate('due_date', '<', $today->toDateString()), 'balance') : null;
        $taskRows = $can('rental.checklist.view') ? $this->todayTasks($user, $buildings) : null;

        $profit = null;
        if ($can('rental.reports.view')) {
            $other = $this->sumByBuilding(OtherIncome::whereIn('building_id', $ids)->whereDate('date', '>=', $monthStart)->whereDate('date', '<=', $monthEnd), 'amount');
            $opex = $this->operatingExpense($ids, $monthStart, $monthEnd);
            $rent = $collected ?? $this->sumByBuilding(Payment::whereIn('building_id', $ids)->where('status', 'received')->whereDate('date', '>=', $monthStart)->whereDate('date', '<=', $monthEnd), 'amount');
            $income = array_sum($rent) + array_sum($other);
            $profit = ['income' => Money::fmt($income), 'expense' => Money::fmt(array_sum($opex)), 'net' => Money::fmt($income - array_sum($opex))];
        }

        return [
            'month' => $month,
            'occupancy' => $units ? $this->occupancy($units) : null,
            'money' => $billed === null && $collected === null && $due === null ? null : [
                'billed' => $billed === null ? null : Money::fmt(array_sum($billed)),
                'collected' => $collected === null ? null : Money::fmt(array_sum($collected)),
                'due' => $due === null ? null : Money::fmt(array_sum($due)),
                'overdue' => $overdue === null ? null : Money::fmt(array_sum($overdue)),
            ],
            'profit' => $profit,
            'pendingExpenses' => $can('core.expenses.approve') ? $this->pendingExpenses($user) : null,
            'tasks' => $taskRows === null ? null : [
                'percent' => TaskService::percent($taskRows['list']),
                'total' => $taskRows['list']->count(),
                'overdue' => $taskRows['list']->filter(fn (TaskInstance $t) => $t->isOverdue())->count(),
                'to_verify' => $can('rental.checklist.review') ? $taskRows['list']->where('status', 'done')->count() : null,
            ],
            'complaints' => $can('rental.complaints.view') ? $this->complaints($ids, $user) : null,
            'notices' => $can('rental.notices.view') ? $this->notices($user) : null,
            'maintenance' => $can('rental.assets.view') ? $this->maintenance($ids) : null,
            'approvals' => ($can('core.approvals.decide') || $can('core.expenses.approve') || $can('construction.materials.manage') || $can('construction.budget.approve'))
                ? Approval::query()->visibleTo($user)->where('status', 'pending')->count()
                : null,
            'contracts' => $can('core.vendors.manage') ? VendorContract::attentionFor($user) : null,
            'documents' => $can('core.vault.view') ? VaultDocument::attentionFor($user) : null,
            'lowStock' => $can('core.inventory.manage') ? $this->lowStock($user) : null,
            'defaulters' => $can('rental.due.view') ? $this->defaulters($ids) : null,
            'expiring' => $can('rental.leases.view') ? $this->expiringLeases($ids, $user) : null,
            'buildings' => $buildings->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'units' => $units ? ($units[$b->id]['total'] ?? 0) : null,
                'occupied' => $units ? ($units[$b->id]['occupied'] ?? 0) : null,
                'collected' => $collected === null ? null : Money::fmt($collected[$b->id] ?? 0),
                'due' => $due === null ? null : Money::fmt($due[$b->id] ?? 0),
                'task_percent' => $taskRows === null ? null : TaskService::percent($taskRows['byBuilding'][$b->id] ?? []),
            ])->values(),
            'trend' => $can('rental.reports.view') ? $this->trend($ids) : null,
        ];
    }

    /** @return array<int, array{total: int, occupied: int, rentable: int}> */
    private function units(Collection $ids): array
    {
        $out = [];
        foreach (Unit::whereIn('building_id', $ids)->selectRaw('building_id, status, COUNT(*) as n')->groupBy('building_id', 'status')->get() as $r) {
            $row = $out[$r->building_id] ?? ['total' => 0, 'occupied' => 0, 'rentable' => 0];
            $row['total'] += $r->n;
            $row['occupied'] += $r->status === 'occupied' ? $r->n : 0;
            $row['rentable'] += $r->status === 'owner_occupied' ? 0 : $r->n;   // owner's own flats are not for rent
            $out[$r->building_id] = $row;
        }

        return $out;
    }

    /** @param  array<int, array{total: int, occupied: int, rentable: int}>  $units */
    private function occupancy(array $units): array
    {
        $total = array_sum(array_column($units, 'total'));
        $occupied = array_sum(array_column($units, 'occupied'));
        $rentable = array_sum(array_column($units, 'rentable'));

        return [
            'total' => $total, 'occupied' => $occupied, 'vacant' => max(0, $rentable - $occupied),
            'percent' => $rentable > 0 ? (int) round($occupied * 100 / $rentable) : null,
        ];
    }

    /** @return array<int, int> cents per building */
    private function sumByBuilding($query, string $column): array
    {
        return $query->selectRaw("building_id, SUM($column) as s")->groupBy('building_id')->pluck('s', 'building_id')
            ->map(fn ($v) => Money::cents($v))->all();
    }

    /** @return array<int|string, int> cents (head-office expenses are included for owner/GM-type users via null key) */
    private function operatingExpense(Collection $ids, string $from, string $to): array
    {
        return Expense::query()->join('core_expense_categories as c', 'c.id', '=', 'core_expenses.category_id')
            ->where('core_expenses.status', 'approved')->where('c.type', 'operating')
            ->whereIn('core_expenses.building_id', $ids)
            ->whereDate('core_expenses.date', '>=', $from)->whereDate('core_expenses.date', '<=', $to)
            ->selectRaw('core_expenses.building_id, SUM(core_expenses.amount) as s')->groupBy('core_expenses.building_id')
            ->pluck('s', 'building_id')->map(fn ($v) => Money::cents($v))->all();
    }

    /** @return array{count: int, amount: string} */
    private function pendingExpenses(User $user): array
    {
        $ids = Building::query()->visibleTo($user)->select('core_buildings.id');
        $q = Expense::query()->where('status', 'pending')->where(function ($w) use ($ids, $user) {
            $w->whereIn('building_id', $ids);
            if (Building::seesAll($user)) {
                $w->orWhereNull('building_id');
            }
        });

        return ['count' => (clone $q)->count(), 'amount' => Money::fmt(Money::cents($q->sum('amount')))];
    }

    /** @return array{list: Collection<int, TaskInstance>, byBuilding: Collection} */
    private function todayTasks(User $user, Collection $buildings): array
    {
        // make sure today's tasks exist even if the nightly job has not run (dev machines, first day ...)
        $this->tasks->generateForDate(today(), $buildings->pluck('id')->all());

        $list = TaskInstance::query()->visibleTo($user)->whereDate('date', today()->toDateString())->get();

        return ['list' => $list, 'byBuilding' => $list->groupBy('building_id')];
    }

    /** @return array{active: int, overdue: int, urgent: int, list: list<array<string, mixed>>} */
    private function complaints(Collection $ids, User $user): array
    {
        $active = \Modules\Rental\Support\CustomerAccess::constrain(Complaint::query(), $user)->whereIn('building_id', $ids)->whereIn('status', Complaint::ACTIVE);

        $list = (clone $active)->with(['building:id,name', 'unit:id,unit_no'])
            ->orderByRaw("priority = 'urgent' desc")->orderBy('due_at')->limit(5)->get()
            ->map(fn (Complaint $c) => [
                'id' => $c->id,
                'ticket_no' => $c->ticket_no,
                'title' => $c->title,
                'place' => trim(($c->building?->name ?? '').($c->unit ? ' · '.$c->unit->unit_no : '')),
                'priority' => $c->priority,
                'status' => $c->status,
                'overdue' => $c->isOverdue(),
            ])->all();

        return [
            'active' => (clone $active)->count(),
            'overdue' => (clone $active)->where('due_at', '<', now())->count(),
            'urgent' => (clone $active)->where('priority', 'urgent')->count(),
            'list' => $list,
        ];
    }

    /** @return array{live: int, pinned: int, upcoming: int, list: list<array<string, mixed>>} */
    private function notices(User $user): array
    {
        $visible = \Modules\Rental\Models\Notice::query()->visibleTo($user);
        $list = (clone $visible)->live()->with('building:id,name')
            ->orderByDesc('is_pinned')->orderByDesc('starts_on')->limit(5)->get()
            ->map(fn ($n) => [
                'id' => $n->id,
                'title' => $n->title,
                'building' => $n->building?->name,
                'starts_on' => $n->starts_on->toDateString(),
                'ends_on' => $n->ends_on?->toDateString(),
                'pinned' => (bool) $n->is_pinned,
            ])->all();

        return [
            'live' => (clone $visible)->live()->count(),
            'pinned' => (clone $visible)->live()->where('is_pinned', true)->count(),
            'upcoming' => (clone $visible)->whereDate('starts_on', '>', today()->toDateString())->count(),
            'list' => $list,
        ];
    }

    /** @return array{overdue: int, due_soon: int, warranty: int} */
    private function maintenance(Collection $ids): array
    {
        $jobs = MaintenanceSchedule::query()->where('is_active', true)
            ->whereHas('asset', fn ($q) => $q->whereIn('building_id', $ids)->where('status', '!=', 'retired'));

        return [
            'overdue' => (clone $jobs)->whereDate('next_due_on', '<', today()->toDateString())->count(),
            'due_soon' => (clone $jobs)->whereDate('next_due_on', '>=', today()->toDateString())->whereDate('next_due_on', '<=', today()->addDays(7)->toDateString())->count(),
            'warranty' => Asset::query()->whereIn('building_id', $ids)->where('status', '!=', 'retired')
                ->whereDate('warranty_until', '>=', today()->toDateString())->whereDate('warranty_until', '<=', today()->addDays(60)->toDateString())->count(),
        ];
    }

    /** Items below their minimum level in the stores the user can see. @return array{count: int, names: list<string>} */
    private function lowStock(User $user): array
    {
        $q = StockBalance::query()
            ->join('core_items as i', 'i.id', '=', 'core_stock_balances.item_id')
            ->whereIn('core_stock_balances.store_id', Store::query()->visibleTo($user)->where('is_active', true)->select('core_stores.id'))
            ->where('i.is_active', true)->where('i.min_stock', '>', 0)
            ->whereColumn('core_stock_balances.qty', '<', 'i.min_stock');

        return [
            'count' => (clone $q)->count(),
            'names' => $q->orderBy('i.name')->distinct()->limit(3)->pluck('i.name')->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function defaulters(Collection $ids): array
    {
        return Bill::query()->whereIn('building_id', $ids)->whereIn('status', Bill::OPEN)->where('balance', '>', 0)
            ->whereDate('due_date', '<', today()->toDateString())
            ->with(['tenant:id,name,phone', 'building:id,name', 'unit:id,unit_no'])->get()
            ->groupBy('tenant_id')
            ->map(fn (Collection $g) => [
                'tenant_id' => $g->first()->tenant_id,
                'name' => $g->first()->tenant?->name,
                'phone' => $g->first()->tenant?->phone,
                'place' => $g->map(fn ($b) => $b->building?->name.' / '.$b->unit?->unit_no)->unique()->implode(', '),
                'amount_cents' => $g->sum(fn ($b) => Money::cents($b->balance)),
                'oldest_due' => $g->min(fn ($b) => $b->due_date->toDateString()),
                'bills' => $g->count(),
            ])
            ->sortByDesc('amount_cents')->take(5)->values()
            ->map(fn ($r) => ['amount' => Money::fmt($r['amount_cents'])] + collect($r)->except('amount_cents')->all())
            ->all();
    }

    /** @return array{count: int, list: list<array<string, mixed>>} */
    private function expiringLeases(Collection $ids, User $user): array
    {
        $q = \Modules\Rental\Support\CustomerAccess::constrain(Lease::query(), $user)->whereIn('building_id', $ids)->where('status', 'active')
            ->whereDate('end_date', '>=', today()->toDateString())
            ->whereDate('end_date', '<=', today()->addDays(60)->toDateString());

        return [
            'count' => (clone $q)->count(),
            'list' => $q->with(['tenant:id,name', 'building:id,name', 'unit:id,unit_no'])->orderBy('end_date')->limit(5)->get()
                ->map(fn (Lease $l) => [
                    'id' => $l->id, 'lease_no' => $l->lease_no, 'tenant' => $l->tenant?->name,
                    'place' => $l->building?->name.' / '.$l->unit?->unit_no, 'end_date' => $l->end_date->toDateString(),
                    'days' => (int) today()->diffInDays($l->end_date),
                ])->all(),
        ];
    }

    /** Income vs operating expense for the last six months (oldest first). */
    private function trend(Collection $ids): array
    {
        $start = today()->startOfMonth()->subMonths(5);
        $months = [];
        for ($i = 0; $i < 6; $i++) {
            $months[$start->copy()->addMonths($i)->format('Y-m')] = ['income' => 0, 'expense' => 0];
        }

        $range = fn ($q, string $col = 'date') => $q->whereDate($col, '>=', $start->toDateString())->whereDate($col, '<=', today()->endOfMonth()->toDateString());

        foreach ($range(Payment::whereIn('building_id', $ids)->where('status', 'received'))->get(['date', 'amount']) as $p) {
            $months[$p->date->format('Y-m')]['income'] += Money::cents($p->amount);
        }
        foreach ($range(OtherIncome::whereIn('building_id', $ids))->get(['date', 'amount']) as $o) {
            $months[$o->date->format('Y-m')]['income'] += Money::cents($o->amount);
        }
        foreach ($range(Expense::query()->with('category:id,type')->where('status', 'approved')->whereIn('building_id', $ids))->get(['date', 'amount', 'category_id']) as $e) {
            if ($e->category->type === 'operating') {
                $months[$e->date->format('Y-m')]['expense'] += Money::cents($e->amount);
            }
        }

        return collect($months)->map(fn ($m, $k) => ['month' => $k, 'income' => Money::fmt($m['income']), 'expense' => Money::fmt($m['expense'])])->values()->all();
    }
}
