<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;

/** The security deposits we still hold for tenants (what we owe them back), lease by lease. */
class DepositReport extends AbstractReport
{
    public function key(): string
    {
        return 'deposits';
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

        $leases = Lease::query()->whereIn('building_id', $ids)->get(['id', 'lease_no', 'building_id', 'unit_id', 'tenant_id', 'status'])->keyBy('id');
        $sums = DepositTransaction::query()->whereIn('lease_id', $leases->keys())->selectRaw('lease_id, type, sum(amount) as total')->groupBy('lease_id', 'type')->get()->groupBy('lease_id');

        $buildings = Building::query()->whereIn('id', $leases->pluck('building_id')->unique())->pluck('name', 'id');
        $units = Unit::withTrashed()->whereIn('id', $leases->pluck('unit_id')->unique())->pluck('unit_no', 'id');
        $tenants = Tenant::withTrashed()->whereIn('id', $leases->pluck('tenant_id')->unique())->pluck('name', 'id');

        $types = ['received', 'adjusted', 'refunded', 'forfeited'];
        $sum = array_fill_keys([...$types, 'balance'], 0);
        $rows = [];

        foreach ($sums as $leaseId => $list) {
            $lease = $leases[$leaseId];
            $v = array_fill_keys($types, 0);
            foreach ($list as $s) {
                $v[$s->type] = Money::cents($s->total);
            }
            $balance = $v['received'] - $v['adjusted'] - $v['refunded'] - $v['forfeited'];
            if ($balance === 0) {
                continue;
            }
            foreach ($types as $t) {
                $sum[$t] += $v[$t];
            }
            $sum['balance'] += $balance;
            $rows[] = ['building' => $buildings[$lease->building_id] ?? '', 'unit' => $units[$lease->unit_id] ?? '', 'tenant' => $tenants[$lease->tenant_id] ?? '', 'lease_no' => $lease->lease_no, 'status' => __('reports.lease_status.'.$lease->status),
                'received' => Money::fmt($v['received']), 'adjusted' => Money::fmt($v['adjusted']), 'refunded' => Money::fmt($v['refunded']), 'forfeited' => Money::fmt($v['forfeited']), 'balance' => Money::fmt($balance)];
        }
        usort($rows, fn ($a, $b) => [$a['building'], $a['unit']] <=> [$b['building'], $b['unit']]);

        return [
            'columns' => [$this->col('building'), $this->col('unit'), $this->col('tenant'), $this->col('lease_no'), $this->col('status'), $this->col('received', 'money'), $this->col('adjusted', 'money'), $this->col('refunded', 'money'), $this->col('forfeited', 'money'), $this->col('balance', 'money')],
            'rows' => $rows,
            'totals' => array_map(fn ($c) => Money::fmt($c), $sum),
            'note' => __('reports.deposits.note'),
        ];
    }
}