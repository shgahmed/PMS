<?php

namespace Modules\Rental\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Support\Money;
use Modules\Rental\Models\PaymentAllocation;

/** A payment matched to a bill: the tenant's advance is used up and the receivable goes down. Dated when both exist. */
class AllocationPoster implements LedgerPoster
{
    public function entry(Model $record): ?array
    {
        /** @var PaymentAllocation $a */
        $a = $record;
        $a->loadMissing(['payment', 'bill']);
        $cents = Money::cents($a->amount);

        if (! $a->payment || ! $a->bill || $a->payment->status !== 'received' || $cents <= 0) {
            return null;
        }

        $date = $a->payment->date;
        if ($a->bill->issue_date && $a->bill->issue_date->gt($date)) {
            $date = $a->bill->issue_date;
        }

        return [
            'date' => $date->toDateString(),
            'memo' => "Receipt {$a->payment->receipt_no} applied to bill {$a->bill->bill_no}",
            'lines' => [
                ['account' => 'advances', 'debit' => $cents, 'building_id' => $a->payment->building_id],
                ['account' => 'ar', 'credit' => $cents, 'building_id' => $a->payment->building_id],
            ],
        ];
    }
}
