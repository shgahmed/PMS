<?php

namespace Modules\Core\Services;

use App\Models\User;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Support\Money;

/**
 * The account of one vendor: bills raise what we owe, approved payments against bills bring it down.
 * Things bought and paid on the spot (an expense with the vendor but no bill) are listed, but they never change the balance.
 * Only what the user may see (buildings) is counted.
 */
class VendorLedgerService
{
    /**
     * @return array{opening: string, entries: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function build(Vendor $vendor, User $user, ?string $from = null, ?string $to = null): array
    {
        $bills = VendorBill::query()->visibleTo($user)->where('vendor_id', $vendor->id)->where('status', 'open')->get();

        $payments = Expense::query()->where('vendor_id', $vendor->id)->where('status', 'approved')
            ->whereIn('vendor_bill_id', $bills->pluck('id'))->get();

        $direct = Expense::query()->where('vendor_id', $vendor->id)->where('status', 'approved')->whereNull('vendor_bill_id')
            ->where(function ($q) use ($user) {
                $q->whereIn('building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
                if (Building::seesAll($user)) {
                    $q->orWhereNull('building_id');
                }
            })->get();

        $rows = collect();
        foreach ($bills as $b) {
            $rows->push(['date' => $b->bill_date->toDateString(), 'order' => 1, 'id' => $b->id, 'type' => 'bill', 'ref' => $b->bill_no ?: '#'.$b->id,
                'text' => $b->description, 'bill_id' => $b->id, 'billed' => Money::cents($b->amount), 'paid' => 0, 'direct' => 0]);
        }
        foreach ($payments as $p) {
            $rows->push(['date' => $p->date->toDateString(), 'order' => 2, 'id' => $p->id, 'type' => 'payment', 'ref' => $p->voucher_no,
                'text' => $p->description, 'bill_id' => $p->vendor_bill_id, 'billed' => 0, 'paid' => Money::cents($p->amount), 'direct' => 0]);
        }
        foreach ($direct as $d) {
            $rows->push(['date' => $d->date->toDateString(), 'order' => 3, 'id' => $d->id, 'type' => 'direct', 'ref' => $d->voucher_no,
                'text' => $d->description, 'bill_id' => null, 'billed' => 0, 'paid' => 0, 'direct' => Money::cents($d->amount)]);
        }

        $rows = $rows->sortBy([['date', 'asc'], ['order', 'asc'], ['id', 'asc']])->values();

        $opening = $from ? $rows->filter(fn ($r) => $r['date'] < $from)->sum(fn ($r) => $r['billed'] - $r['paid']) : 0;
        $inRange = $rows->filter(fn ($r) => (! $from || $r['date'] >= $from) && (! $to || $r['date'] <= $to))->values();

        $running = $opening;
        $entries = $inRange->map(function ($r) use (&$running) {
            $running += $r['billed'] - $r['paid'];

            return [
                'date' => $r['date'], 'type' => $r['type'], 'ref' => $r['ref'], 'text' => $r['text'], 'bill_id' => $r['bill_id'], 'expense_id' => $r['type'] === 'bill' ? null : $r['id'],
                'billed' => $r['billed'] ? Money::fmt($r['billed']) : null,
                'paid' => $r['paid'] ? Money::fmt($r['paid']) : null,
                'direct' => $r['direct'] ? Money::fmt($r['direct']) : null,
                'balance' => Money::fmt($running),
            ];
        })->all();

        // "now" figures ignore the date filter: what do we owe today?
        $billed = $bills->sum(fn ($b) => Money::cents($b->amount));
        $paid = $payments->sum(fn ($p) => Money::cents($p->amount));
        $overdue = 0;
        foreach ($bills as $b) {
            if ($b->due_date && $b->due_date->lt(today())) {
                $overdue += max(0, Money::cents($b->amount) - $payments->where('vendor_bill_id', $b->id)->sum(fn ($p) => Money::cents($p->amount)));
            }
        }

        return [
            'opening' => Money::fmt((int) $opening),
            'entries' => $entries,
            'totals' => [
                'billed' => Money::fmt($billed), 'paid' => Money::fmt($paid), 'balance' => Money::fmt($billed - $paid),
                'overdue' => Money::fmt($overdue), 'direct' => Money::fmt($direct->sum(fn ($d) => Money::cents($d->amount))),
            ],
        ];
    }
}
