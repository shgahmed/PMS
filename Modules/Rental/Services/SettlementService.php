<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Settlement;
use Modules\Rental\Support\Money;

/**
 * Move-out: ends the lease, bills the last (part) month, uses the deposit for unpaid dues first, then for
 * damages and other deductions, and refunds what is left. Everything is posted in one transaction.
 */
class SettlementService
{
    public function __construct(
        private readonly LeaseService $leases,
        private readonly BillingService $billing,
        private readonly PaymentService $payments,
    ) {}

    /**
     * What the account looks like right now (nothing is changed).
     *
     * @return array{deposit: string, bills: list<array<string, mixed>>, dues: string, unbilled_estimate: string, final_month: string}
     */
    public function preview(Lease $lease, Carbon $moveOut): array
    {
        $bills = $this->openBills($lease)->get();
        $month = $moveOut->format('Y-m');

        $estimate = 0;
        if ($lease->isHolding() && $moveOut->gte($lease->start_date) && ! Bill::where('lease_id', $lease->id)->monthly()->where('billing_month', $month)->exists()) {
            $start = $moveOut->copy()->startOfMonth()->max($lease->start_date);
            $days = (int) $start->diffInDays($moveOut) + 1;
            $dim = $moveOut->daysInMonth;
            $full = Money::cents($lease->rentOn($moveOut->copy()->startOfMonth())) + Money::cents($lease->service_charge);
            $estimate = $days >= $dim ? $full : (int) round($full * $days / $dim);
        }

        return [
            'deposit' => Money::fmt($lease->depositBalanceCents()),
            'bills' => $bills->map(fn (Bill $b) => ['id' => $b->id, 'bill_no' => $b->bill_no, 'month' => $b->billing_month, 'balance' => (float) $b->balance])->all(),
            'dues' => Money::fmt($bills->sum(fn (Bill $b) => Money::cents($b->balance))),
            'unbilled_estimate' => Money::fmt($estimate),
            'final_month' => $month,
        ];
    }

    /**
     * @param  array{move_out_on: string, reason?: ?string, bill_final_month?: bool, refund_method?: ?string, notes?: ?string, lines?: list<array{kind?: string, description: string, amount: float|int|string}>}  $data
     */
    public function settle(Lease $lease, array $data, User $user): Settlement
    {
        return DB::transaction(function () use ($lease, $data, $user) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if ($lease->settlement()->exists()) {
                $this->fail('status', 'This lease is already settled.');
            }
            $moveOut = Carbon::parse($data['move_out_on'])->startOfDay();

            $lines = [];
            foreach (array_values($data['lines'] ?? []) as $i => $line) {
                $amount = Money::cents($line['amount'] ?? 0);
                if ($amount <= 0 || trim((string) ($line['description'] ?? '')) === '') {
                    $this->fail("lines.$i.amount", 'Each deduction needs a description and an amount.');
                }
                $lines[] = ['kind' => $line['kind'] ?? 'other', 'description' => trim($line['description']), 'amount' => $amount];
            }

            // 1. end the lease (this also frees the unit and lets the last month be billed pro rata)
            if ($lease->isHolding()) {
                $this->leases->terminate($lease, $moveOut, $data['reason'] ?? 'Move-out');
            } elseif ($lease->status !== 'terminated') {
                $this->fail('status', 'Only an active, expired or terminated lease can be settled.');
            }
            $lease->refresh();

            // 2. the last (part) month
            if (($data['bill_final_month'] ?? true) && $moveOut->gte($lease->start_date)) {
                $bill = $this->billing->generateForLease($lease, $moveOut->format('Y-m'), $user);
                if ($bill && $bill->status === 'draft') {
                    $this->billing->issue($bill);
                }
            }

            // 3. unpaid dues of this tenancy are paid from the deposit first
            $dues = $this->openBills($lease)->get()->sum(fn (Bill $b) => Money::cents($b->balance));
            $deposit = $lease->depositBalanceCents();
            $toDues = min($deposit, $dues);

            if ($toDues > 0) {
                $this->payments->receive($lease->tenant, $lease->building_id, [
                    'amount' => Money::fmt($toDues), 'date' => $moveOut->toDateString(), 'method' => 'deposit',
                    'note' => "Deposit used at move-out of {$lease->lease_no}", 'lease_ids' => $lease->chainIds(),
                ], $user);
                $this->leases->recordDeposit($lease, ['type' => 'adjusted', 'amount' => Money::fmt($toDues), 'date' => $moveOut->toDateString(), 'note' => 'Applied to unpaid dues'], $user);
            }

            // 4. deductions, as far as the deposit reaches
            $deductions = array_sum(array_column($lines, 'amount'));
            $left = $deposit - $toDues;
            $fromDeposit = min($left, $deductions);

            if ($fromDeposit > 0) {
                $this->leases->recordDeposit($lease, ['type' => 'forfeited', 'amount' => Money::fmt($fromDeposit), 'date' => $moveOut->toDateString(), 'note' => 'Deductions at move-out'], $user);
            }

            // 5. the rest goes back
            $refund = $left - $fromDeposit;
            if ($refund > 0) {
                $this->leases->recordDeposit($lease, [
                    'type' => 'refunded', 'amount' => Money::fmt($refund), 'date' => $moveOut->toDateString(),
                    'method' => $data['refund_method'] ?? 'cash', 'note' => 'Refund at move-out',
                ], $user);
            }

            $settlement = Settlement::create([
                'lease_id' => $lease->id,
                'move_out_on' => $moveOut->toDateString(),
                'deposit_held' => Money::fmt($deposit),
                'dues_total' => Money::fmt($dues),
                'dues_paid_from_deposit' => Money::fmt($toDues),
                'dues_left' => Money::fmt($dues - $toDues),
                'deductions_total' => Money::fmt($deductions),
                'deductions_from_deposit' => Money::fmt($fromDeposit),
                'shortfall' => Money::fmt($deductions - $fromDeposit),
                'refund' => Money::fmt(max(0, $refund)),
                'refund_method' => $refund > 0 ? ($data['refund_method'] ?? 'cash') : null,
                'notes' => $data['notes'] ?? null,
                'settled_by' => $user->id,
            ]);

            foreach ($lines as $l) {
                $settlement->lines()->create(['kind' => $l['kind'], 'description' => $l['description'], 'amount' => Money::fmt($l['amount'])]);
            }

            return $settlement->load('lines');
        });
    }

    /** Unpaid bills of this tenancy (this lease and the ones it was renewed from). */
    private function openBills(Lease $lease): Builder
    {
        return Bill::query()->whereIn('lease_id', $lease->chainIds())->whereIn('status', Bill::OPEN)->where('balance', '>', 0)->orderBy('due_date')->orderBy('id');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
