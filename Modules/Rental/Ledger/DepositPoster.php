<?php

namespace Modules\Rental\Ledger;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;
use Modules\Core\Support\Money;
use Modules\Rental\Models\DepositTransaction;

/**
 * The security deposit is the tenant's money, so it is a liability: received (+), refunded (-), kept for damage (-, becomes income).
 * "Adjusted" (used against dues) is not posted here: that happens through the payment made with method "deposit".
 */
class DepositPoster implements LedgerPoster
{
    public function entry(Model $record): ?array
    {
        /** @var DepositTransaction $d */
        $d = $record;
        $cents = Money::cents($d->amount);
        // a deposit moved from the old lease to the new one never leaves the building's liability, so nothing is posted
        $carried = $d->method === 'transfer' || str_starts_with((string) $d->note, 'Carried from') || str_starts_with((string) $d->note, 'Carried to');
        // Cash for this deposit already came in through the advance-bill receipt, so posting it again would count the money twice.
        $fromAdvanceBill = str_starts_with((string) $d->note, 'Advance bill ');
        if ($cents <= 0 || $carried || $fromAdvanceBill || ! in_array($d->type, ['received', 'refunded', 'forfeited'], true)) {
            return null;
        }

        $d->loadMissing('lease');
        $building = $d->lease?->building_id;
        $money = PaymentPoster::RECEIVED_IN[$d->method ?? 'cash'] ?? 'cash';
        if ($money === 'deposits') {
            $money = 'cash';
        }

        $lines = match ($d->type) {
            'received' => [['account' => $money, 'debit' => $cents], ['account' => 'deposits', 'credit' => $cents]],
            'refunded' => [['account' => 'deposits', 'debit' => $cents], ['account' => $money, 'credit' => $cents]],
            default => [['account' => 'deposits', 'debit' => $cents], ['account' => 'forfeit', 'credit' => $cents]],
        };

        return [
            'date' => $d->date->toDateString(),
            'memo' => 'Deposit '.$d->type.($d->lease ? " ({$d->lease->lease_no})" : '').($d->note ? ': '.$d->note : ''),
            'lines' => array_map(fn ($l) => $l + ['building_id' => $building], $lines),
        ];
    }
}
