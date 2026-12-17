<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Complaint;

/** Complaints of the period: how many, how many are fixed, how long it took, repeats and cost. */
class ComplaintReport extends AbstractReport
{
    public function key(): string
    {
        return 'complaints';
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
        return ['building', 'period', ['key' => 'group', 'options' => ['category', 'building'], 'default' => 'category']];
    }

    public function build(User $user, array $filters): array
    {
        $group = ($filters['choice']['group'] ?? 'category') === 'building' ? 'building' : 'category';
        $ids = $this->buildingIds($user, $filters['building'] ?? null);

        $items = Complaint::query()->whereIn('building_id', $ids)->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $filters['from']->copy()->startOfDay())->where('created_at', '<', $filters['to']->copy()->addDay()->startOfDay())
            ->get(['id', 'building_id', 'category', 'status', 'created_at', 'resolved_at', 'is_repeat', 'cost']);
        $buildings = Building::query()->whereIn('id', $items->pluck('building_id')->unique())->pluck('name', 'id');

        $mk = fn () => ['total' => 0, 'done' => 0, 'open' => 0, 'days' => 0.0, 'timed' => 0, 'repeat' => 0, 'cost' => 0];
        $add = function (array $g, Complaint $c) {
            $g['total']++;
            $g['repeat'] += $c->is_repeat ? 1 : 0;
            $g['cost'] += Money::cents($c->cost ?? 0);
            in_array($c->status, Complaint::ACTIVE, true) ? $g['open']++ : $g['done']++;
            if ($c->resolved_at) {
                $g['days'] += $c->created_at->diffInSeconds($c->resolved_at, true) / 86400;
                $g['timed']++;
            }

            return $g;
        };

        $groups = [];
        $all = $mk();
        foreach ($items as $c) {
            $label = $group === 'building' ? ($buildings[$c->building_id] ?? '') : __('reports.complaint_category.'.$c->category);
            $groups[$label] = $add($groups[$label] ?? $mk(), $c);
            $all = $add($all, $c);
        }        ksort($groups);

        $line = fn (string $label, array $g) => ['group' => $label, 'total' => $g['total'], 'done' => $g['done'], 'open' => $g['open'], 'avg_days' => $g['timed'] ? round($g['days'] / $g['timed'], 1) : null, 'repeat' => $g['repeat'], 'cost' => Money::fmt($g['cost'])];

        return [
            'columns' => [['key' => 'group', 'label' => __('reports.col.group_'.$group), 'type' => 'text'], $this->col('total', 'int'), $this->col('done', 'int'), $this->col('open', 'int'), $this->col('avg_days', 'decimal'), $this->col('repeat', 'int'), $this->col('cost', 'money')],
            'rows' => array_map(fn ($label, $g) => $line((string) $label, $g), array_keys($groups), array_values($groups)),
            'totals' => array_diff_key($line('', $all), ['group' => 1]),
        ];
    }
}