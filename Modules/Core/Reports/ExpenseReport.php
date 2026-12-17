<?php

namespace Modules\Core\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Vendor;
use Modules\Core\Support\Money;

/** Approved expenses of the period, added up by category, building, vendor or month. */
class ExpenseReport extends AbstractReport
{
    public function key(): string
    {
        return 'expenses';
    }

    public function permission(): string
    {
        return 'core.reports.view';
    }

    public function filters(): array
    {
        return ['building', 'period', ['key' => 'group', 'options' => ['category', 'building', 'vendor', 'month'], 'default' => 'category']];
    }

    public function build(User $user, array $filters): array
    {
        $group = in_array($filters['choice']['group'] ?? null, ['category', 'building', 'vendor', 'month'], true) ? $filters['choice']['group'] : 'category';
        $selection = $filters['building'] ?? null;
        $ids = $this->buildingIds($user, $selection);
        $head = $this->withHeadOffice($user, $selection);

        $query = Expense::query()->where('status', 'approved')
            ->where('date', '>=', $filters['from']->toDateString())->where('date', '<', $filters['to']->copy()->addDay()->toDateString());
        if ($this->onlyHeadOffice($selection)) {
            $query->whereNull('building_id');
        } else {
            $query->where(function ($q) use ($ids, $head) {
                $q->whereIn('building_id', $ids);
                if ($head) {
                    $q->orWhereNull('building_id');
                }
            });
        }

        $lines = $query->selectRaw('building_id, category_id, vendor_id, date, sum(amount) as total, count(*) as n')
            ->groupBy('building_id', 'category_id', 'vendor_id', 'date')->get();

        $categories = ExpenseCategory::query()->whereIn('id', $lines->pluck('category_id')->unique())->get()->keyBy('id');
        $buildings = Building::query()->whereIn('id', $lines->pluck('building_id')->filter()->unique())->pluck('name', 'id');
        $vendors = Vendor::withTrashed()->whereIn('id', $lines->pluck('vendor_id')->filter()->unique())->pluck('name', 'id');

        $buckets = [];
        foreach ($lines as $l) {
            [$sort, $label] = match ($group) {
                'building' => [(string) ($buildings[$l->building_id] ?? 'zzz'), $l->building_id ? ($buildings[$l->building_id] ?? '#'.$l->building_id) : $this->headOfficeLabel()],
                'vendor' => [(string) ($vendors[$l->vendor_id] ?? 'zzz'), $l->vendor_id ? ($vendors[$l->vendor_id] ?? '#'.$l->vendor_id) : __('reports.no_vendor')],
                'month' => [$l->date->format('Y-m'), $l->date->format('Y-m')],
                default => [(string) ($categories[$l->category_id]?->name ?? ''), $this->named($categories[$l->category_id]?->name, $categories[$l->category_id]?->name_bn)],
            };
            $buckets[$sort.'|'.$label] ??= ['label' => $label, 'sort' => $sort, 'count' => 0, 'cents' => 0];
            $buckets[$sort.'|'.$label]['count'] += (int) $l->n;
            $buckets[$sort.'|'.$label]['cents'] += Money::cents($l->total);
        }

        $total = array_sum(array_column($buckets, 'cents'));
        $rows = array_values($buckets);
        usort($rows, fn ($a, $b) => $group === 'month' ? strcmp($a['sort'], $b['sort']) : ($b['cents'] <=> $a['cents']));

        return [
            'columns' => [['key' => 'group', 'label' => __('reports.col.group_'.$group), 'type' => 'text'], $this->col('count', 'int'), $this->col('amount', 'money'), $this->col('share', 'percent')],
            'rows' => array_map(fn ($r) => ['group' => $r['label'], 'count' => $r['count'], 'amount' => Money::fmt($r['cents']), 'share' => $total > 0 ? round($r['cents'] * 100 / $total, 1) : 0], $rows),
            'totals' => ['count' => array_sum(array_column($rows, 'count')), 'amount' => Money::fmt($total), 'share' => $total > 0 ? 100 : 0],
        ];
    }
}