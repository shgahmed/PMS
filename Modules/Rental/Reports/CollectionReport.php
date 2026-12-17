<?php

namespace Modules\Rental\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Reports\AbstractReport;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Payment;

/** Rent billed for the months of the period against what has been paid on those bills, building by building. */
class CollectionReport extends AbstractReport
{
    public function key(): string
    {
        return 'collection';
    }

    public function permission(): string
    {
        return 'rental.reports.view';
    }

    public function build(User $user, array $filters): array
    {
        $ids = $this->buildingIds($user, $filters['building'] ?? null);

        $bills = Bill::query()->whereIn('building_id', $ids)->whereIn('status', ['issued', 'partial', 'paid'])
            ->where('billing_month', '>=', $filters['from']->format('Y-m'))->where('billing_month', '<=', $filters['to']->format('Y-m'))
            ->selectRaw('building_id, count(*) as n, sum(total) as billed, sum(paid_amount) as paid, sum(balance) as due')->groupBy('building_id')->get()->keyBy('building_id');

        $receipts = Payment::query()->whereIn('building_id', $ids)->where('status', 'received')
            ->where('date', '>=', $filters['from']->toDateString())->where('date', '<', $filters['to']->copy()->addDay()->toDateString())
            ->selectRaw('building_id, sum(amount) as total')->groupBy('building_id')->pluck('total', 'building_id');

        $names = Building::query()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id');
        $t = ['n' => 0, 'billed' => 0, 'paid' => 0, 'due' => 0, 'receipts' => 0];
        $rows = [];

        foreach ($names as $id => $name) {
            $b = $bills->get($id);
            $row = ['n' => (int) ($b->n ?? 0), 'billed' => Money::cents($b->billed ?? 0), 'paid' => Money::cents($b->paid ?? 0), 'due' => Money::cents($b->due ?? 0), 'receipts' => Money::cents($receipts[$id] ?? 0)];
            if (array_sum($row) === 0) {
                continue;
            }
            foreach ($row as $k => $v) {
                $t[$k] += $v;
            }
            $rows[] = ['building' => $name, 'bills' => $row['n'], 'billed' => Money::fmt($row['billed']), 'collected' => Money::fmt($row['paid']), 'outstanding' => Money::fmt($row['due']),
                'efficiency' => $row['billed'] > 0 ? round($row['paid'] * 100 / $row['billed'], 1) : null, 'receipts' => Money::fmt($row['receipts'])];
        }

        return [
            'columns' => [$this->col('building'), $this->col('bills', 'int'), $this->col('billed', 'money'), $this->col('collected', 'money'), $this->col('outstanding', 'money'), $this->col('efficiency', 'percent'), $this->col('receipts', 'money')],
            'rows' => $rows,
            'totals' => ['bills' => $t['n'], 'billed' => Money::fmt($t['billed']), 'collected' => Money::fmt($t['paid']), 'outstanding' => Money::fmt($t['due']),
                'efficiency' => $t['billed'] > 0 ? round($t['paid'] * 100 / $t['billed'], 1) : null, 'receipts' => Money::fmt($t['receipts'])],
            'note' => __('reports.collection.note'),
        ];
    }
}