<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;

/** Who lives where now: one line per running lease. */
class TenantListReport extends AbstractReport
{
    public function key(): string
    {
        return 'tenants';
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
        return ['building'];
    }

    public function build(User $user, array $filters): array
    {
        $ids = $this->buildingIds($user, $filters['building'] ?? null);

        $leases = Lease::query()->whereIn('building_id', $ids)->where('status', 'active')->get();
        $buildings = Building::query()->whereIn('id', $leases->pluck('building_id')->unique())->pluck('name', 'id');
        $units = Unit::withTrashed()->whereIn('id', $leases->pluck('unit_id')->unique())->pluck('unit_no', 'id');
        $tenants = Tenant::withTrashed()->whereIn('id', $leases->pluck('tenant_id')->unique())->get(['id', 'name', 'phone', 'type'])->keyBy('id');

        $rent = 0;
        $rows = $leases->map(function (Lease $l) use ($buildings, $units, $tenants, &$rent) {
            $rent += Money::cents($l->rent);
            $t = $tenants[$l->tenant_id] ?? null;

            return ['building' => $buildings[$l->building_id] ?? '', 'unit' => $units[$l->unit_id] ?? '', 'tenant' => $t?->name ?? '', 'phone' => $t?->phone ?? '', 'type' => $t ? __('reports.tenant_type.'.$t->type) : '', 'lease_no' => $l->lease_no,
                'start_date' => $l->start_date->toDateString(), 'end_date' => $l->end_date->toDateString(), 'rent' => Money::fmt(Money::cents($l->rent))];
        })->sortBy(fn ($r) => $r['building'].'|'.str_pad($r['unit'], 8, '0', STR_PAD_LEFT))->values()->all();

        return [
            'columns' => [$this->col('building'), $this->col('unit'), $this->col('tenant'), $this->col('phone'), $this->col('type'), $this->col('lease_no'), $this->col('start_date', 'date'), $this->col('end_date', 'date'), $this->col('rent', 'money')],
            'rows' => $rows,
            'totals' => ['rent' => Money::fmt($rent)],
        ];
    }
}