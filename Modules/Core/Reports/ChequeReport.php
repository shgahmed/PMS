<?php

namespace Modules\Core\Reports;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Models\Cheque;
use Modules\Core\Support\Money;

/** Cheques received and issued, by the date written on them. */
class ChequeReport extends AbstractReport
{
    public function key(): string
    {
        return 'cheques';
    }

    public function permission(): string
    {
        return 'core.ledger.view';
    }

    public function build(User $user, array $filters): array
    {
        $selection = $filters['building'] ?? null;
        $ids = $this->buildingIds($user, $selection);
        $head = $this->withHeadOffice($user, $selection);

        $query = Cheque::query()
            ->where('cheque_date', '>=', $filters['from']->toDateString())->where('cheque_date', '<', $filters['to']->copy()->addDay()->toDateString());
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

        $cheques = $query->orderBy('cheque_date')->orderBy('id')->get();
        $buildings = Building::query()->whereIn('id', $cheques->pluck('building_id')->filter()->unique())->pluck('name', 'id');

        $total = 0;
        $rows = $cheques->map(function (Cheque $c) use ($buildings, &$total) {
            if (! in_array($c->status, ['cancelled', 'bounced'], true)) {
                $total += Money::cents($c->amount);
            }

            return [
                'date' => $c->cheque_date->toDateString(), 'direction' => __('reports.direction.'.$c->direction), 'cheque_no' => $c->cheque_no, 'bank' => $c->bank_name,
                'party' => $c->party_name, 'building' => $c->building_id ? ($buildings[$c->building_id] ?? '#'.$c->building_id) : $this->headOfficeLabel(),
                'amount' => Money::fmt(Money::cents($c->amount)), 'status' => __('reports.cheque_status.'.$c->status),
            ];
        })->all();

        return [
            'columns' => [$this->col('date', 'date'), $this->col('direction'), $this->col('cheque_no'), $this->col('bank'), $this->col('party'), $this->col('building'), $this->col('amount', 'money'), $this->col('status')],
            'rows' => $rows,
            'totals' => ['amount' => Money::fmt($total)],
            'note' => __('reports.cheques.note'),
        ];
    }
}