<?php

namespace Modules\Core\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Models\PettyCashTxn;
use Modules\Core\Support\Money;

/**
 * Cash moving into and out of the petty cash box. What the box pays out is an expense (paid with "petty_cash"), so those
 * movements are not posted here a second time.
 */
class PettyCashPoster implements LedgerPoster
{
    public function entry(Model $record): ?array
    {
        /** @var PettyCashTxn $t */
        $t = $record;
        $cents = Money::cents($t->amount);
        if ($cents <= 0 || ! in_array($t->type, ['float_in', 'replenish', 'return'], true)) {
            return null;
        }

        $t->loadMissing('account');
        $in = $t->type !== 'return';

        return [
            'date' => $t->date->toDateString(),
            'memo' => ($in ? 'Petty cash given' : 'Petty cash returned').($t->note ? ': '.$t->note : ''),
            'lines' => [
                ['account' => 'petty', 'debit' => $in ? $cents : 0, 'credit' => $in ? 0 : $cents, 'building_id' => $t->account?->building_id],
                ['account' => 'cash', 'debit' => $in ? 0 : $cents, 'credit' => $in ? $cents : 0, 'building_id' => $t->account?->building_id],
            ],
        ];
    }
}
