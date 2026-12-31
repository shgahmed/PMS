<?php

namespace Modules\Rental\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Bill;

/** An issued bill: the tenant owes us (receivable), and the income is earned. A discount is shown as its own line, not hidden. */
class BillPoster implements LedgerPoster
{
    private const INCOME = ['rent' => 'rent', 'service' => 'service', 'utility' => 'utility', 'late_fee' => 'late_fee', 'advance' => 'deposits'];

    public function entry(Model $record): ?array
    {
        /** @var Bill $b */
        $b = $record;
        if (! in_array($b->status, ['issued', 'partial', 'paid'], true) || ! $b->issue_date) {
            return null;
        }

        $total = Money::cents($b->total);
        $income = [];
        foreach ($b->items()->get(['kind', 'amount']) as $item) {
            $key = self::INCOME[$item->kind] ?? 'charges';
            $income[$key] = ($income[$key] ?? 0) + Money::cents($item->amount);
        }

        $earned = array_sum($income);
        if ($earned === 0 && $total > 0) {   // a bill with a total but no items: call it rent rather than lose it
            $income = ['rent' => $total];
            $earned = $total;
        }
        $discount = max(0, $earned - $total);
        if ($total === 0 && $discount === 0) {
            return null;
        }

        $lines = [['account' => 'ar', 'debit' => $total, 'building_id' => $b->building_id]];
        if ($discount > 0) {
            $lines[] = ['account' => 'discount', 'debit' => $discount, 'building_id' => $b->building_id];
        }
        foreach ($income as $key => $cents) {
            $lines[] = ['account' => $key, 'credit' => $cents, 'building_id' => $b->building_id];
        }

        $label = $b->isAdvance() ? 'Advance bill' : 'Bill';

        return ['date' => $b->issue_date->toDateString(), 'memo' => "{$label} {$b->bill_no} ({$b->billing_month})", 'lines' => $lines];
    }
}
