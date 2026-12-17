<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;

/** Leases that end in the next 30 - 180 days. */
class LeaseExpiryReport extends AbstractReport
{
    public function key(): string
    {
        return 'lease_expiry';
    }

    public function group(): string
    {
        return 'operational';
    }

    public function permission(): string
    {
        return 'rental.reports.view';
    }

    public function filters(): array
    {
        return ['building', ['key' => 'days', 'options' => ['30', '60', '90', '180'], 'default' => '90']];
    }

    public function build(User $user, array $filters): array
    {
        $ids = $this->buildingIds($user, $filters['building'] ?? null);
        $days = (int) ($filters['choice']['days'] ?? 90);
        $days = in_array($days, [30, 60, 90, 180], true) ? $days : 90;
        $today = today();

        $leases = Lease::query()->whereIn('building_id', $ids)->where('status', 'active')
            ->whereDate('end_date', '>=', $today->toDateString())->whereDate('end_date', '<=', $today->copy()->addDays($days)->toDateString())
            ->orderBy('end_date')->get();

        $buildings = Building::query()->whereIn('id', $leases->pluck('building_id')->unique())->pluck('name', 'id');
        $units = Unit::withTrashed()->whereIn('id', $leases->pluck('unit_id')->unique())->pluck('unit_no', 'id');
        $tenants = Tenant::withTrashed()->whereIn('id', $leases->pluck('tenant_id')->unique())->get(['id', 'name', 'phone'])->keyBy('id');

        $rent = 0;
        $rows = $leases->map(function (Lease $l) use ($buildings, $units, $tenants, $today, &$rent) {
            $rent += Money::cents($l->rent);

            return ['building' => $buildings[$l->building_id] ?? '', 'unit' => $units[$l->unit_id] ?? '', 'tenant' => $tenants[$l->tenant_id]->name ?? '', 'phone' => $tenants[$l->tenant_id]->phone ?? '', 'lease_no' => $l->lease_no,
                'end_date' => $l->end_date->toDateString(), 'days_left' => (int) $today->diffInDays($l->end_date->copy()->startOfDay(), false), 'rent' => Money::fmt(Money::cents($l->rent))];
        })->all();

        return [
            'columns' => [$this->col('building'), $this->col('unit'), $this->col('tenant'), $this->col('phone'), $this->col('lease_no'), $this->col('end_date', 'date'), $this->col('days_left', 'int'), $this->col('rent', 'money')],
            'rows' => $rows,
            'totals' => ['rent' => Money::fmt($rent)],
            'note' => __('reports.lease_expiry.note', ['days' => $days]),
        ];
    }
}