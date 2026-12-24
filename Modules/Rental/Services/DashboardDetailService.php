<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\MaintenanceSchedule;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Unit;

/**
 * The rows behind one dashboard figure. Same building scope and permission rules as the
 * numbers themselves, so a click never shows more than the card was allowed to count.
 */
class DashboardDetailService
{
    private const LIMIT = 40;

    /**
     * @param  array{metric: string, filter?: string|null, month?: string|null, building_id?: int|null}  $input
     * @return array{metric: string, summary: list<array{key: string, value: string}>, rows: list<array<string, mixed>>, truncated: bool, more: string|null}
     */
    public function forUser(User $user, array $input): array
    {
        $buildings = Building::query()->visibleTo($user)->where('is_active', true)->orderBy('name');
        if (! empty($input['building_id'])) {
            $buildings->where('core_buildings.id', $input['building_id']);
        }
        $list = $buildings->get(['core_buildings.id', 'name']);
        abort_if(! empty($input['building_id']) && $list->isEmpty(), 403);

        $ids = $list->pluck('id');
        $names = $list->pluck('name', 'id');
        $filter = $input['filter'] ?? '';
        $month = $input['month'] ?? today()->format('Y-m');

        return match ($input['metric']) {
            'buildings' => $this->buildings($user, $list),
            'units' => $this->units($user, $ids, $names, $filter ?: 'all'),
            'occupancy' => $this->units($user, $ids, $names, 'all'),
            'billed' => $this->billed($user, $ids, $names, $month),
            'collected' => $this->payments($user, $ids, $names, $month),
            'net' => $this->net($user, $ids, $names, $month),
            'overdue' => $this->dues($user, $ids, $names, true),
            'due' => $this->dues($user, $ids, $names, false),
            'trend' => $this->trend($user, $ids, $names, $month, $filter === 'expense' ? 'expense' : 'income'),
            'building' => $this->building($user, $ids, $names),
            'maintenance' => $this->maintenance($user, $ids, $names, $filter ?: 'open'),
            'notices' => $this->notices($user, $filter ?: 'live'),
            'complaints' => $this->complaints($user, $ids, $filter ?: 'active'),
            default => abort(404),
        };
    }

    /** @param  Collection<int, Building>  $buildings */
    private function buildings(User $user, Collection $buildings): array
    {
        $this->allow($user, 'rental.buildings.view');
        $ids = $buildings->pluck('id');
        $counts = Unit::query()->whereIn('building_id', $ids)
            ->selectRaw('building_id, COUNT(*) as n, SUM(status = ?) as occupied', ['occupied'])
            ->groupBy('building_id')->get()->keyBy('building_id');

        $rows = $buildings->map(function (Building $b) use ($counts, $user) {
            $c = $counts[$b->id] ?? null;
            $total = (int) ($c->n ?? 0);
            $occupied = (int) ($c->occupied ?? 0);

            return [
                'title' => $b->name,
                'subtitle' => $user->can('rental.units.view') ? $occupied.' / '.$total : null,
                'value' => $user->can('rental.units.view') && $total > 0 ? (int) round($occupied * 100 / $total).'%' : null,
                'href' => route('rental.buildings.show', $b->id),
            ];
        })->values()->all();

        return $this->pack('buildings', [['key' => 'count', 'value' => (string) $buildings->count()]], $rows, route('rental.buildings.index'));
    }

    private function units(User $user, Collection $ids, Collection $names, string $filter): array
    {
        $this->allow($user, 'rental.units.view');

        $query = Unit::query()->whereIn('building_id', $ids)->with('building:id,name');
        match ($filter) {
            'occupied' => $query->where('status', 'occupied'),
            'vacant' => $query->whereNotIn('status', ['occupied', 'owner_occupied']),
            'owner' => $query->where('status', 'owner_occupied'),
            default => null,
        };

        $total = (clone $query)->count();
        $units = $query->orderBy('building_id')->orderBy('unit_no')->limit(self::LIMIT)->get();
        $leases = Lease::query()->whereIn('unit_id', $units->pluck('id'))->where('status', 'active')
            ->with('tenant:id,name')->get()->keyBy('unit_id');

        $rows = $units->map(function (Unit $u) use ($leases, $user) {
            $tenant = $leases[$u->id]->tenant->name ?? null;

            return [
                'title' => ($u->building?->name ?? '').' / '.$u->unit_no,
                'subtitle' => trim(($tenant ? $tenant.' · ' : '').$u->status),
                'value' => $u->base_rent,
                'status' => $u->status,
                'href' => $user->can('rental.units.view') ? route('rental.units.show', $u->id) : null,
            ];
        })->all();

        $more = route('rental.units.index', array_filter([
            'status' => match ($filter) {
                'occupied' => 'occupied',
                'vacant' => 'vacant',
                'owner' => 'owner_occupied',
                default => null,
            },
        ]));

        return $this->pack('units', [['key' => 'count', 'value' => (string) $total]], $rows, $more, $total > self::LIMIT);
    }

    private function billed(User $user, Collection $ids, Collection $names, string $month): array
    {
        $this->allow($user, 'rental.bills.view');

        $query = Bill::query()->whereIn('building_id', $ids)
            ->whereIn('status', ['issued', 'partial', 'paid'])
            ->where('billing_month', $month)
            ->with(['tenant:id,name', 'unit:id,unit_no', 'building:id,name']);

        $total = (clone $query)->count();
        $sum = Money::fmt(Money::cents((clone $query)->sum('total')));
        $rows = $query->orderBy('building_id')->orderBy('unit_id')->limit(self::LIMIT)->get()->map(fn (Bill $b) => [
            'title' => ($b->building?->name ?? '').' / '.($b->unit?->unit_no ?? ''),
            'subtitle' => ($b->tenant?->name ?? '').' · '.$b->bill_no,
            'value' => $b->total,
            'href' => route('rental.bills.show', $b->id),
        ])->all();

        return $this->pack('billed', [
            ['key' => 'count', 'value' => (string) $total],
            ['key' => 'amount', 'value' => $sum],
        ], $rows, route('rental.bills.index', ['month' => $month]), $total > self::LIMIT);
    }

    private function payments(User $user, Collection $ids, Collection $names, string $month): array
    {
        $this->allow($user, 'rental.payments.view');
        $from = $month.'-01';
        $to = \Carbon\Carbon::createFromFormat('Y-m-d', $from)->endOfMonth()->toDateString();

        $query = Payment::query()->whereIn('building_id', $ids)->where('status', 'received')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with(['tenant:id,name', 'building:id,name']);

        $total = (clone $query)->count();
        $sum = Money::fmt(Money::cents((clone $query)->sum('amount')));
        $rows = $query->orderByDesc('date')->orderByDesc('id')->limit(self::LIMIT)->get()->map(fn (Payment $p) => [
            'title' => $p->tenant?->name ?? $p->receipt_no,
            'subtitle' => ($p->building?->name ?? '').' · '.$p->date->toDateString().' · '.$p->receipt_no,
            'value' => $p->amount,
            'href' => route('rental.payments.show', $p->id),
        ])->all();

        return $this->pack('collected', [
            ['key' => 'count', 'value' => (string) $total],
            ['key' => 'amount', 'value' => $sum],
        ], $rows, route('rental.payments.index', ['from' => $from, 'to' => $to]), $total > self::LIMIT);
    }

    private function dues(User $user, Collection $ids, Collection $names, bool $overdueOnly): array
    {
        $this->allow($user, 'rental.due.view');

        $query = Bill::query()->whereIn('building_id', $ids)->whereIn('status', Bill::OPEN)->where('balance', '>', 0)
            ->when($overdueOnly, fn ($q) => $q->whereDate('due_date', '<', today()->toDateString()))
            ->with(['tenant:id,name', 'unit:id,unit_no', 'building:id,name']);

        $total = (clone $query)->count();
        $sum = Money::fmt(Money::cents((clone $query)->sum('balance')));
        $rows = $query->orderBy('due_date')->limit(self::LIMIT)->get()->map(fn (Bill $b) => [
            'title' => $b->tenant?->name ?? $b->bill_no,
            'subtitle' => ($b->building?->name ?? '').' / '.($b->unit?->unit_no ?? '').' · '.$b->due_date->toDateString(),
            'value' => $b->balance,
            'href' => $user->can('rental.bills.view') ? route('rental.bills.show', $b->id) : route('rental.due.index'),
        ])->all();

        return $this->pack($overdueOnly ? 'overdue' : 'due', [
            ['key' => 'count', 'value' => (string) $total],
            ['key' => 'amount', 'value' => $sum],
        ], $rows, route('rental.due.index'), $total > self::LIMIT);
    }

    private function net(User $user, Collection $ids, Collection $names, string $month): array
    {
        $this->allow($user, 'rental.reports.view');

        return $this->monthMoney($user, $ids, $month, 'net');
    }

    private function trend(User $user, Collection $ids, Collection $names, string $month, string $side): array
    {
        $this->allow($user, 'rental.reports.view');

        return $this->monthMoney($user, $ids, $month, $side);
    }

    /** Income (rent + other) and operating expense of one month. */
    private function monthMoney(User $user, Collection $ids, string $month, string $side): array
    {
        $from = $month.'-01';
        $to = \Carbon\Carbon::createFromFormat('Y-m-d', $from)->endOfMonth()->toDateString();

        $payments = $user->can('rental.payments.view')
            ? Payment::query()->whereIn('building_id', $ids)->where('status', 'received')
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->with(['tenant:id,name', 'building:id,name'])->orderByDesc('date')->limit(self::LIMIT)->get()
            : collect();
        $other = OtherIncome::query()->whereIn('building_id', $ids)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with('building:id,name')->orderByDesc('date')->limit(self::LIMIT)->get();
        $expenses = Expense::query()->with(['category:id,name,type', 'building:id,name'])
            ->where('status', 'approved')->whereIn('building_id', $ids)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->orderByDesc('date')->limit(self::LIMIT)->get()
            ->filter(fn (Expense $e) => $e->category?->type === 'operating');

        $incomeRows = $payments->map(fn (Payment $p) => [
            'title' => $p->tenant?->name ?? $p->receipt_no,
            'subtitle' => ($p->building?->name ?? '').' · '.$p->date->toDateString(),
            'value' => $p->amount,
            'href' => route('rental.payments.show', $p->id),
            'group' => 'income',
        ])->concat($other->map(fn (OtherIncome $o) => [
            'title' => $o->source,
            'subtitle' => ($o->building?->name ?? '').' · '.$o->date->toDateString(),
            'value' => $o->amount,
            'href' => null,
            'group' => 'income',
        ]));

        $expenseRows = $expenses->map(fn (Expense $e) => [
            'title' => $e->category?->name ?? '#'.$e->id,
            'subtitle' => ($e->building?->name ?? '').' · '.$e->date->toDateString(),
            'value' => $e->amount,
            'href' => $user->can('core.expenses.view') ? route('core.expenses.show', $e->id) : null,
            'group' => 'expense',
        ]);

        $incomeTotal = ($user->can('rental.payments.view') ? Money::cents(Payment::query()->whereIn('building_id', $ids)->where('status', 'received')->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->sum('amount')) : 0)
            + Money::cents(OtherIncome::query()->whereIn('building_id', $ids)->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->sum('amount'));
        $expenseTotal = Money::cents(
            Expense::query()->join('core_expense_categories as c', 'c.id', '=', 'core_expenses.category_id')
                ->where('core_expenses.status', 'approved')->where('c.type', 'operating')
                ->whereIn('core_expenses.building_id', $ids)
                ->whereDate('core_expenses.date', '>=', $from)->whereDate('core_expenses.date', '<=', $to)
                ->sum('core_expenses.amount')
        );

        $rows = match ($side) {
            'income' => $incomeRows->values(),
            'expense' => $expenseRows->values(),
            default => $incomeRows->concat($expenseRows)->values(),
        };

        return $this->pack($side === 'net' ? 'net' : 'trend', [
            ['key' => 'income', 'value' => Money::fmt($incomeTotal)],
            ['key' => 'expense', 'value' => Money::fmt($expenseTotal)],
            ['key' => 'net', 'value' => Money::fmt($incomeTotal - $expenseTotal)],
        ], $rows->take(self::LIMIT)->all(), null, $rows->count() > self::LIMIT);
    }

    private function building(User $user, Collection $ids, Collection $names): array
    {
        abort_unless($ids->count() === 1, 404);
        $id = $ids->first();
        $summary = [];
        $rows = [];

        if ($user->can('rental.units.view')) {
            $units = Unit::query()->where('building_id', $id)->orderBy('unit_no')->limit(self::LIMIT)->get();
            $summary[] = ['key' => 'units', 'value' => (string) Unit::query()->where('building_id', $id)->count()];
            $summary[] = ['key' => 'occupied', 'value' => (string) Unit::query()->where('building_id', $id)->where('status', 'occupied')->count()];
            foreach ($units as $u) {
                $rows[] = [
                    'title' => $u->unit_no,
                    'subtitle' => $u->status,
                    'value' => $u->base_rent,
                    'status' => $u->status,
                    'href' => route('rental.units.show', $u->id),
                ];
            }
        }

        return $this->pack('building', $summary, $rows, $user->can('rental.buildings.view') ? route('rental.buildings.show', $id) : null);
    }

    private function maintenance(User $user, Collection $ids, Collection $names, string $filter): array
    {
        $this->allow($user, 'rental.assets.view');

        if ($filter === 'warranty') {
            $assets = Asset::query()->whereIn('building_id', $ids)->where('status', '!=', 'retired')
                ->whereDate('warranty_until', '>=', today()->toDateString())
                ->whereDate('warranty_until', '<=', today()->addDays(60)->toDateString())
                ->with('building:id,name')->orderBy('warranty_until')->limit(self::LIMIT)->get();

            $rows = $assets->map(fn (Asset $a) => [
                'title' => $a->name,
                'subtitle' => ($a->building?->name ?? '').' · '.$a->warranty_until?->toDateString(),
                'value' => null,
                'href' => route('rental.maintenance.index'),
            ])->all();

            return $this->pack('maintenance', [['key' => 'count', 'value' => (string) count($rows)]], $rows, route('rental.maintenance.index'));
        }

        $jobs = MaintenanceSchedule::query()->where('is_active', true)
            ->whereHas('asset', fn ($q) => $q->whereIn('building_id', $ids)->where('status', '!=', 'retired'))
            ->with(['asset:id,name,building_id', 'asset.building:id,name']);

        match ($filter) {
            'overdue' => $jobs->whereDate('next_due_on', '<', today()->toDateString()),
            'due_soon' => $jobs->whereDate('next_due_on', '>=', today()->toDateString())->whereDate('next_due_on', '<=', today()->addDays(7)->toDateString()),
            default => $jobs->whereDate('next_due_on', '<=', today()->addDays(7)->toDateString()),
        };

        $total = (clone $jobs)->count();
        $rows = $jobs->orderBy('next_due_on')->limit(self::LIMIT)->get()->map(fn (MaintenanceSchedule $s) => [
            'title' => $s->asset?->name ?? '#'.$s->id,
            'subtitle' => ($s->asset?->building?->name ?? '').' · '.$s->next_due_on->toDateString(),
            'value' => null,
            'href' => route('rental.maintenance.index'),
        ])->all();

        return $this->pack('maintenance', [['key' => 'count', 'value' => (string) $total]], $rows, route('rental.maintenance.index'), $total > self::LIMIT);
    }

    private function notices(User $user, string $filter): array
    {
        $this->allow($user, 'core.dashboard.notices');
        $this->allow($user, 'rental.notices.view');

        $query = \Modules\Rental\Models\Notice::query()->visibleTo($user);
        match ($filter) {
            'upcoming' => $query->whereDate('starts_on', '>', today()->toDateString()),
            'pinned' => $query->live()->where('is_pinned', true),
            'all' => $query,
            default => $query->live(),
        };

        $total = (clone $query)->count();
        $rows = $query->with('building:id,name')->orderByDesc('is_pinned')->orderByDesc('starts_on')->limit(self::LIMIT)->get()
            ->map(fn ($n) => [
                'title' => $n->title,
                'subtitle' => trim(($n->building?->name ?? '').' · '.$n->starts_on->toDateString().($n->ends_on ? ' – '.$n->ends_on->toDateString() : '')),
                'value' => null,
                'status' => $n->isLive() ? 'live' : ($n->starts_on->gt(today()) ? 'upcoming' : 'ended'),
                'href' => $user->can('rental.notices.view') ? route('rental.notices.index', ['view' => 'all']) : null,
            ])->all();

        return $this->pack('notices', [
            ['key' => 'count', 'value' => (string) $total],
        ], $rows, route('rental.notices.index', ['view' => 'all']), $total > self::LIMIT);
    }

    private function complaints(User $user, Collection $ids, string $filter): array
    {
        $this->allow($user, 'core.dashboard.complaints');
        $this->allow($user, 'rental.complaints.view');

        $query = \Modules\Rental\Support\CustomerAccess::constrain(Complaint::query(), $user)->whereIn('building_id', $ids);
        match ($filter) {
            'overdue' => $query->whereIn('status', Complaint::ACTIVE)->where('due_at', '<', now()),
            'urgent' => $query->whereIn('status', Complaint::ACTIVE)->where('priority', 'urgent'),
            default => $query->whereIn('status', Complaint::ACTIVE),
        };

        $total = (clone $query)->count();
        $rows = $query->with(['building:id,name', 'unit:id,unit_no'])
            ->orderByRaw("priority = 'urgent' desc")->orderBy('due_at')->limit(self::LIMIT)->get()
            ->map(fn (Complaint $c) => [
                'title' => $c->ticket_no.' · '.$c->title,
                'subtitle' => trim(($c->building?->name ?? '').($c->unit ? ' · '.$c->unit->unit_no : '')),
                'value' => null,
                'status' => $c->status,
                'href' => route('rental.complaints.show', $c->id),
            ])->all();

        return $this->pack('complaints', [['key' => 'count', 'value' => (string) $total]], $rows, route('rental.complaints.index'), $total > self::LIMIT);
    }

    private function allow(User $user, string $permission): void
    {
        abort_unless($user->can($permission), 403);
    }

    /**
     * @param  list<array{key: string, value: string}>  $summary
     * @param  list<array<string, mixed>>  $rows
     * @return array{metric: string, summary: list<array{key: string, value: string}>, rows: list<array<string, mixed>>, truncated: bool, more: string|null}
     */
    private function pack(string $metric, array $summary, array $rows, ?string $more, bool $truncated = false): array
    {
        return compact('metric', 'summary', 'rows', 'truncated', 'more');
    }
}
