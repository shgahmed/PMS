<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Unit;

/** How many units are let, empty or out of use now, and the rent the empty ones could bring each month. */
class OccupancyReport extends AbstractReport
{
    public function key(): string
    {
        return 'occupancy';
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

        $units = Unit::query()->whereIn('building_id', $ids)->get(['building_id', 'status', 'base_rent']);
        $names = Building::query()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id');

        $t = ['units' => 0, 'occupied' => 0, 'vacant' => 0, 'other' => 0, 'loss' => 0, 'rentable' => 0];
        $rows = [];
        foreach ($names as $id => $name) {
            $mine = $units->where('building_id', $id);
            if ($mine->isEmpty()) {
                continue;
            }
            $occupied = $mine->where('status', 'occupied')->count();
            $vacant = $mine->where('status', 'vacant');
            $other = $mine->count() - $occupied - $vacant->count();
            $rentable = $mine->count() - $mine->where('status', 'owner_occupied')->count();
            $loss = $vacant->sum(fn ($u) => Money::cents($u->base_rent));

            $t['units'] += $mine->count();
            $t['occupied'] += $occupied;
            $t['vacant'] += $vacant->count();
            $t['other'] += $other;
            $t['loss'] += $loss;
            $t['rentable'] += $rentable;
            $rows[] = ['building' => $name, 'units' => $mine->count(), 'occupied' => $occupied, 'vacant' => $vacant->count(), 'other' => $other, 'occupancy' => $rentable > 0 ? round($occupied * 100 / $rentable, 1) : null, 'loss' => Money::fmt($loss)];
        }

        return [
            'columns' => [$this->col('building'), $this->col('units', 'int'), $this->col('occupied', 'int'), $this->col('vacant', 'int'), $this->col('other', 'int'), $this->col('occupancy', 'percent'), $this->col('loss', 'money')],
            'rows' => $rows,
            'totals' => ['units' => $t['units'], 'occupied' => $t['occupied'], 'vacant' => $t['vacant'], 'other' => $t['other'], 'occupancy' => $t['rentable'] > 0 ? round($t['occupied'] * 100 / $t['rentable'], 1) : null, 'loss' => Money::fmt($t['loss'])],
            'note' => __('reports.occupancy.note'),
        ];
    }
}