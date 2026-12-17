<?php

namespace Modules\Core\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Services\BudgetService;
use Modules\Core\Support\Money;

/** What was planned for the months of the period and what was spent. */
class BudgetActualReport extends AbstractReport
{
    public function __construct(private readonly BudgetService $budgets) {}

    public function key(): string
    {
        return 'budget_actual';
    }

    public function permission(): string
    {
        return 'core.budget.view';
    }

    public function build(User $user, array $filters): array
    {
        $selection = $filters['building'] ?? null;
        $ids = $this->buildingIds($user, $selection);
        $head = $this->withHeadOffice($user, $selection);
        if ($this->onlyHeadOffice($selection)) {
            $ids = [];
        }

        $from = $filters['from']->copy()->startOfMonth();
        $to = $filters['to']->copy()->startOfMonth();
        $lines = [];

        for ($year = $from->year; $year <= $to->year && $year - $from->year < 5; $year++) {
            foreach ($this->budgets->figures($ids, $head, $year) as $l) {
                $key = sprintf('%04d-%02d', $year, $l['month']);
                if ($key < $from->format('Y-m') || $key > $to->format('Y-m')) {
                    continue;
                }
                $k = ($l['building_id'] ?? 0).'|'.$l['category_id'];
                $lines[$k] ??= ['building_id' => $l['building_id'], 'category_id' => $l['category_id'], 'budget' => 0, 'actual' => 0];
                $lines[$k]['budget'] += $l['budget'];
                $lines[$k]['actual'] += $l['actual'];
            }
        }

        $buildings = Building::query()->pluck('name', 'id');
        $categories = ExpenseCategory::query()->get()->keyBy('id');
        $rows = [];
        $sumB = 0;
        $sumA = 0;
        foreach ($lines as $l) {
            $sumB += $l['budget'];
            $sumA += $l['actual'];
            $rows[] = [
                'building' => $l['building_id'] ? ($buildings[$l['building_id']] ?? '#'.$l['building_id']) : $this->headOfficeLabel(),
                'category' => $this->named($categories[$l['category_id']]?->name, $categories[$l['category_id']]?->name_bn),
                'budget' => Money::fmt($l['budget']), 'actual' => Money::fmt($l['actual']), 'left' => Money::fmt($l['budget'] - $l['actual']),
                'percent' => $l['budget'] > 0 ? round($l['actual'] * 100 / $l['budget'], 1) : null,
            ];
        }
        usort($rows, fn ($a, $b) => [$a['building'], $a['category']] <=> [$b['building'], $b['category']]);

        return [
            'columns' => [$this->col('building'), $this->col('category'), $this->col('budget', 'money'), $this->col('actual', 'money'), $this->col('left', 'money'), $this->col('used', 'percent')],
            'rows' => array_map(fn ($r) => ['used' => $r['percent']] + $r, $rows),
            'totals' => ['budget' => Money::fmt($sumB), 'actual' => Money::fmt($sumA), 'left' => Money::fmt($sumB - $sumA), 'used' => $sumB > 0 ? round($sumA * 100 / $sumB, 1) : null],
        ];
    }
}