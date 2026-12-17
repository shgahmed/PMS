<?php

namespace Modules\Rental\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Support\Money;
use Modules\Rental\Models\OtherIncome;

/** Parking, billboard, tower ... money that does not come from a bill. The cash box is assumed (a manual journal can move it). */
class OtherIncomePoster implements LedgerPoster
{
    private const ACCOUNT = [
        'parking' => 'inc_parking', 'billboard' => 'inc_billboard', 'tower' => 'inc_tower', 'hall' => 'inc_hall',
        'vending' => 'inc_vending', 'interest' => 'inc_interest',
    ];

    public function entry(Model $record): ?array
    {
        /** @var OtherIncome $i */
        $i = $record;
        $cents = Money::cents($i->amount);
        if ($cents <= 0) {
            return null;
        }

        return [
            'date' => $i->date->toDateString(),
            'memo' => ucfirst($i->source).' income'.($i->note ? ': '.$i->note : ''),
            'lines' => [
                ['account' => 'cash', 'debit' => $cents, 'building_id' => $i->building_id],
                ['account' => self::ACCOUNT[$i->source] ?? 'inc_other', 'credit' => $cents, 'building_id' => $i->building_id],
            ],
        ];
    }
}
