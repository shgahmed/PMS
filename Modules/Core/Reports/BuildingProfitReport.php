<?php

namespace Modules\Core\Reports;

use App\Models\User;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Support\Money;

/** Income, costs and the result of every building, from the books. */
class BuildingProfitReport extends AbstractReport
{
    public function __construct(private readonly LedgerReportService $ledger) {}

    public function key(): string
    {
        return 'building_profit';
    }

    public function permission(): string
    {
        return 'core.ledger.view';
    }

    public function build(User $user, array $filters): array
    {
        $selection = $filters['building'] ?? null;
        $this->buildingIds($user, $selection);   // refuses a building the person may not see

        $data = $this->ledger->profitByBuilding($user, $filters['from'], $filters['to']);
        $rows = collect($data['rows'])->filter(function ($r) use ($selection) {
            if ($selection === null || $selection === '') {
                return true;
            }

            return $selection === 'head_office' ? $r['building_id'] === null : (int) $r['building_id'] === (int) $selection;
        })->values();

        $income = 0;
        $expense = 0;
        $out = $rows->map(function ($r) use (&$income, &$expense) {
            $in = Money::cents($r['income']);
            $ex = Money::cents($r['expense']);
            $income += $in;
            $expense += $ex;

            return ['building' => $r['name'] ?? $this->headOfficeLabel(), 'income' => $r['income'], 'expense' => $r['expense'], 'net' => $r['net'], 'margin' => $in > 0 ? round(($in - $ex) * 100 / $in, 1) : null];
        })->all();

        return [
            'columns' => [$this->col('building'), $this->col('income', 'money'), $this->col('expense', 'money'), $this->col('net', 'money'), $this->col('margin', 'percent')],
            'rows' => $out,
            'totals' => ['income' => Money::fmt($income), 'expense' => Money::fmt($expense), 'net' => Money::fmt($income - $expense), 'margin' => $income > 0 ? round(($income - $expense) * 100 / $income, 1) : null],
            'note' => __('reports.building_profit.note'),
        ];
    }
}