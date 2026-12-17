<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;

/** Unpaid rent, tenant by tenant, by how long it is overdue (today). */
class AgingReport extends AbstractReport
{
    public function key(): string
    {
        return 'aging';
    }

    public function permission(): string
    {
        return 'rental.reports.view';
    }

    public function filters(): array
    {
        return ['building'];
    }

    public function build(User $user, array $filters): array
    {
        $ids = $this->buildingIds($user, $filters['building'] ?? null);
        $today = today();

        $bills = Bill::query()->whereIn('building_id', $ids)->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->get(['id', 'building_id', 'unit_id', 'tenant_id', 'due_date', 'balance']);
        $buildings = Building::query()->whereIn('id', $bills->pluck('building_id')->unique())->pluck('name', 'id');
        $units = Unit::withTrashed()->whereIn('id', $bills->pluck('unit_id')->unique())->pluck('unit_no', 'id');
        $tenants = Tenant::withTrashed()->whereIn('id', $bills->pluck('tenant_id')->unique())->get(['id', 'name', 'phone'])->keyBy('id');

        $buckets = ['current', 'd30', 'd60', 'd90', 'd90plus'];
        $groups = [];
        foreach ($bills as $b) {
            $late = (int) $b->due_date->copy()->startOfDay()->diffInDays($today, false);   // positive: days past the due date
            $bucket = $late <= 0 ? 'current' : ($late <= 30 ? 'd30' : ($late <= 60 ? 'd60' : ($late <= 90 ? 'd90' : 'd90plus')));
            $k = $b->building_id.'|'.$b->unit_id.'|'.$b->tenant_id;
            $groups[$k] ??= ['building_id' => $b->building_id, 'unit_id' => $b->unit_id, 'tenant_id' => $b->tenant_id, 'current' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'd90plus' => 0, 'total' => 0];
            $groups[$k][$bucket] += Money::cents($b->balance);
            $groups[$k]['total'] += Money::cents($b->balance);
        }
        usort($groups, fn ($a, $b) => $b['total'] <=> $a['total']);

        $sum = array_fill_keys([...$buckets, 'total'], 0);
        $rows = [];
        foreach ($groups as $g) {
            $row = ['building' => $buildings[$g['building_id']] ?? '', 'unit' => $units[$g['unit_id']] ?? '', 'tenant' => $tenants[$g['tenant_id']]->name ?? '', 'phone' => $tenants[$g['tenant_id']]->phone ?? ''];
            foreach ([...$buckets, 'total'] as $k) {
                $row[$k] = Money::fmt($g[$k]);
                $sum[$k] += $g[$k];
            }
            $rows[] = $row;
        }

        return [
            'columns' => [$this->col('building'), $this->col('unit'), $this->col('tenant'), $this->col('phone'), $this->col('current', 'money'), $this->col('d30', 'money'), $this->col('d60', 'money'), $this->col('d90', 'money'), $this->col('d90plus', 'money'), $this->col('total', 'money')],
            'rows' => $rows,
            'totals' => array_map(fn ($c) => Money::fmt($c), $sum),
            'note' => __('reports.aging.note', ['date' => $today->toDateString()]),
        ];
    }
}