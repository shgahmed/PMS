<?php

namespace Modules\Rental\Services;

use Illuminate\Support\Collection;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Support\Money;

/** Tenant statement: bills, received payments and deposit movements, with an optional date range. */
class TenantStatementService
{
    /**
     * @param  Collection<int, int>  $visibleBuildingIds
     * @return array{opening: string, opening_deposit: string, billed: string, paid: string, deposit_held: string, balance: string, rows: list<array<string, mixed>>}
     */
    public function build(Tenant $tenant, Collection $visibleBuildingIds, ?string $from, ?string $to): array
    {
        $entries = $this->entries($tenant->id, $visibleBuildingIds)
            ->sortBy([['date', 'asc'], ['sort', 'asc'], ['id', 'asc']])
            ->values();

        $openingDue = 0;
        $openingDeposit = 0;
        $period = collect();

        foreach ($entries as $entry) {
            if ($from && $entry['date'] < $from) {
                $openingDue += $entry['billed'] - $entry['paid'];
                $openingDeposit += $entry['deposit_in'] - $entry['deposit_out'];

                continue;
            }
            if ($to && $entry['date'] > $to) {
                continue;
            }
            $period->push($entry);
        }

        $due = $openingDue;
        $deposit = $openingDeposit;
        $billed = 0;
        $paid = 0;

        $rows = $period->map(function (array $entry) use (&$due, &$deposit, &$billed, &$paid) {
            $due += $entry['billed'] - $entry['paid'];
            $deposit += $entry['deposit_in'] - $entry['deposit_out'];
            $billed += $entry['billed'];
            $paid += $entry['paid'];

            return [
                'date' => $entry['date'],
                'type' => $entry['type'],
                'deposit_type' => $entry['deposit_type'],
                'advance' => $entry['advance'],
                'ref' => $entry['ref'],
                'link' => $entry['link'],
                'description' => $entry['description'],
                'debit' => Money::fmt($entry['billed']),
                'credit' => Money::fmt($entry['paid']),
                'deposit' => Money::fmt($entry['deposit_in'] - $entry['deposit_out']),
                'balance' => Money::fmt($due),
                'deposit_balance' => Money::fmt($deposit),
            ];
        })->values()->all();

        return [
            'opening' => Money::fmt($openingDue),
            'opening_deposit' => Money::fmt($openingDeposit),
            'billed' => Money::fmt($billed),
            'paid' => Money::fmt($paid),
            'deposit_held' => Money::fmt($deposit),
            'balance' => Money::fmt($due),
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int, int>  $visibleBuildingIds
     * @return Collection<int, array<string, mixed>>
     */
    private function entries(int $tenantId, Collection $visibleBuildingIds): Collection
    {
        $entries = collect();

        Bill::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('building_id', $visibleBuildingIds)
            ->whereIn('status', ['issued', 'partial', 'paid'])
            ->with('unit:id,unit_no')
            ->get()
            ->each(function (Bill $bill) use ($entries) {
                $month = $bill->billing_month;
                $unit = $bill->unit?->unit_no;
                $entries->push([
                    'id' => $bill->id,
                    'date' => $bill->issue_date?->toDateString() ?? $bill->due_date->toDateString(),
                    'sort' => 1,
                    'type' => 'bill',
                    'deposit_type' => null,
                    'advance' => $bill->isAdvance(),
                    'ref' => $bill->bill_no,
                    'link' => route('rental.bills.show', $bill->id),
                    'description' => trim($month.($unit ? " · {$unit}" : '')),
                    'billed' => Money::cents($bill->total),
                    'paid' => 0,
                    'deposit_in' => 0,
                    'deposit_out' => 0,
                ]);
            });

        Payment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('building_id', $visibleBuildingIds)
            ->where('status', 'received')
            ->get()
            ->each(function (Payment $payment) use ($entries) {
                $entries->push([
                    'id' => $payment->id,
                    'date' => $payment->date->toDateString(),
                    'sort' => 2,
                    'type' => 'payment',
                    'deposit_type' => null,
                    'advance' => false,
                    'ref' => $payment->receipt_no,
                    'link' => route('rental.payments.show', $payment->id),
                    'description' => $payment->method.($payment->ref_no ? " · {$payment->ref_no}" : ''),
                    'billed' => 0,
                    'paid' => Money::cents($payment->amount),
                    'deposit_in' => 0,
                    'deposit_out' => 0,
                ]);
            });

        DepositTransaction::query()
            ->whereHas('lease', fn ($q) => $q->where('tenant_id', $tenantId)->whereIn('building_id', $visibleBuildingIds))
            ->with('lease:id,lease_no')
            ->get()
            ->each(function (DepositTransaction $deposit) use ($entries) {
                $cents = Money::cents($deposit->amount);
                $in = $deposit->type === 'received' ? $cents : 0;
                $out = $deposit->type === 'received' ? 0 : $cents;
                $entries->push([
                    'id' => $deposit->id,
                    'date' => $deposit->date->toDateString(),
                    'sort' => 3,
                    'type' => 'deposit',
                    'deposit_type' => $deposit->type,
                    'advance' => false,
                    'ref' => $deposit->lease?->lease_no,
                    'link' => $deposit->lease_id ? route('rental.leases.show', $deposit->lease_id) : null,
                    'description' => trim(($deposit->method ? $deposit->method.' · ' : '').($deposit->note ?? '')),
                    'billed' => 0,
                    'paid' => 0,
                    'deposit_in' => $in,
                    'deposit_out' => $out,
                ]);
            });

        return $entries;
    }
}
