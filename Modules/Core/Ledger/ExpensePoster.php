<?php

namespace Modules\Core\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Models\Account;
use Modules\Core\Models\Expense;
use Modules\Core\Support\Money;

/** An approved expense: the cost on one side, how it was paid on the other. Capital items go to the balance sheet, not to profit. */
class ExpensePoster implements LedgerPoster
{
    public const PAID_WITH = ['cash' => 'cash', 'bkash' => 'mobile', 'nagad' => 'mobile', 'rocket' => 'mobile', 'bank' => 'bank', 'cheque' => 'bank', 'petty_cash' => 'petty'];

    public function entry(Model $record): ?array
    {
        /** @var Expense $e */
        $e = $record;
        $cents = Money::cents($e->amount);
        if ($e->status !== 'approved' || $cents <= 0) {
            return null;
        }

        $e->loadMissing('category');
        // Construction capital sits in WIP until handover capitalises it into Fixed Assets.
        $cost = $e->category?->type === 'capital'
            ? Account::sys($e->module === 'construction' ? 'wip' : 'capex')
            : Account::forCategory($e->category);

        return [
            'date' => $e->date->toDateString(),
            'memo' => trim(($e->voucher_no ? $e->voucher_no.' ' : '').$e->description),
            'lines' => [
                ['account' => $cost, 'debit' => $cents, 'building_id' => $e->building_id],
                ['account' => self::PAID_WITH[$e->payment_method] ?? 'cash', 'credit' => $cents, 'building_id' => $e->building_id],
            ],
        ];
    }
}
