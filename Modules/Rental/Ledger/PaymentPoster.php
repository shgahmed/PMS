<?php

namespace Modules\Rental\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Payment;

/**
 * Money received. It first sits as "tenant advance" (a debt to the tenant); matching it to bills moves it to the receivable
 * (see AllocationPoster). A payment made with the tenant's own deposit comes out of the deposit liability instead of the till.
 */
class PaymentPoster implements LedgerPoster
{
    public const RECEIVED_IN = [
        'cash' => 'cash', 'bkash' => 'mobile', 'nagad' => 'mobile', 'rocket' => 'mobile',
        'bank' => 'bank', 'cheque' => 'bank', 'card' => 'bank', 'online' => 'bank', 'deposit' => 'deposits',
        'held' => 'deposits',
    ];

    public function entry(Model $record): ?array
    {
        /** @var Payment $p */
        $p = $record;
        $cents = Money::cents($p->amount);
        if ($p->status !== 'received' || $cents <= 0) {
            return null;
        }

        return [
            'date' => $p->date->toDateString(),
            'memo' => "Receipt {$p->receipt_no}".(in_array($p->method, ['deposit', 'held'], true) ? ' (from security deposit)' : ''),
            'lines' => [
                ['account' => self::RECEIVED_IN[$p->method] ?? 'cash', 'debit' => $cents, 'building_id' => $p->building_id],
                ['account' => 'advances', 'credit' => $cents, 'building_id' => $p->building_id],
            ],
        ];
    }
}
