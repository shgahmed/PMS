<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\PaymentAllocation;
use Modules\Rental\Support\Money;

/**
 * The advance a new tenant owes is its own bill, separate from monthly rent.
 * Paying that bill is what puts the money into the deposit ledger.
 */
class AdvanceBillService
{
    public const HELD = 'held';

    public const NOTE = 'Advance bill ';

    public function __construct(
        private readonly BillingService $billing,
        private readonly PaymentService $payments,
        private readonly LeaseService $leases,
    ) {}

    /** Create and issue the advance bill when a new active lease has an advance amount. */
    public function ensure(Lease $lease, User $user): ?Bill
    {
        return DB::transaction(function () use ($lease, $user) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);
            $existing = $this->existing($lease);

            if ($existing) {
                $this->settleFromHeld($lease, $user);

                return $existing->fresh();
            }

            if (! $this->shouldBill($lease)) {
                return null;
            }

            $amount = Money::cents($lease->advance_amount);
            $bill = Bill::create([
                'building_id' => $lease->building_id,
                'unit_id' => $lease->unit_id,
                'lease_id' => $lease->id,
                'tenant_id' => $lease->tenant_id,
                'billing_month' => $lease->start_date->format('Y-m'),
                'bill_kind' => Bill::ADVANCE,
                'due_date' => $lease->start_date->toDateString(),
                'status' => 'draft',
                'notes' => 'Advance amount for lease '.$lease->lease_no,
                'created_by' => $user->id,
            ]);
            $bill->items()->create([
                'kind' => 'advance',
                'description' => 'Advance amount',
                'qty' => 1,
                'rate' => Money::fmt($amount),
                'amount' => Money::fmt($amount),
            ]);
            $bill->fill([
                'subtotal' => Money::fmt($amount),
                'late_fee' => 0,
                'previous_due' => 0,
                'total' => Money::fmt($amount),
                'balance' => Money::fmt($amount),
                'paid_amount' => 0,
            ])->save();

            $issued = $this->billing->issue($bill);
            $this->settleFromHeld($lease->fresh(), $user);

            return $issued->fresh();
        });
    }

    /** Existing leases that have an advance and no advance bill yet. */
    public function backfill(User $user): int
    {
        $created = 0;
        $leases = Lease::query()
            ->whereNull('parent_lease_id')
            ->where('advance_amount', '>', 0)
            ->whereIn('status', ['active', 'expired', 'terminated'])
            ->whereDoesntHave('settlement')
            ->orderBy('id')
            ->get();

        foreach ($leases as $lease) {
            if ($this->existing($lease)) {
                continue;
            }
            if ($this->ensure($lease, $user)) {
                $created++;
            }
        }

        return $created;
    }

    /** A cash receipt against the advance bill is recorded as deposit held. */
    public function collectFromPayment(Payment $payment, Bill $bill): void
    {
        if (! $bill->isAdvance() || $payment->method === self::HELD || $payment->status !== 'received') {
            return;
        }

        $cents = Money::cents(
            PaymentAllocation::query()->where('payment_id', $payment->id)->where('bill_id', $bill->id)->sum('amount')
        );
        if ($cents <= 0) {
            return;
        }

        $note = self::NOTE.$bill->bill_no.' · '.$payment->receipt_no;
        $lease = Lease::query()->find($bill->lease_id);
        if (! $lease || DepositTransaction::query()->where('lease_id', $lease->id)->where('note', $note)->exists()) {
            return;
        }

        $user = $payment->collector ?? User::query()->find($lease->created_by) ?? User::query()->orderBy('id')->first();
        if (! $user) {
            return;
        }

        $this->leases->recordDeposit($lease, [
            'type' => 'received',
            'amount' => Money::fmt($cents),
            'date' => $payment->date->toDateString(),
            'method' => $payment->method,
            'note' => $note,
        ], $user);
    }

    /** A reversed receipt takes back the deposit that receipt had placed in the ledger. */
    public function releasePayment(Payment $payment): void
    {
        $notes = DepositTransaction::query()
            ->where('note', 'like', self::NOTE.'% · '.$payment->receipt_no)
            ->get();

        foreach ($notes as $deposit) {
            $lease = $deposit->lease;
            $deposit->delete();
            if ($lease) {
                $user = $payment->collector ?? User::query()->find($lease->created_by);
                if ($user) {
                    $this->settleFromHeld($lease->fresh(), $user);
                }
            }
        }
    }

    /**
     * Deposit already held, and not already collected through the advance bill,
     * pays the open advance bill without taking the money a second time.
     */
    public function settleFromHeld(Lease $lease, User $user): void
    {
        $bill = $this->existing($lease);
        if (! $bill || ! in_array($bill->status, Bill::OPEN, true) || Money::cents($bill->balance) <= 0) {
            return;
        }

        $available = $this->heldOutsideBill($lease, $bill);
        $take = min($available, Money::cents($bill->fresh()->balance));
        if ($take <= 0) {
            return;
        }

        $tenant = $lease->tenant()->first();
        if (! $tenant) {
            return;
        }

        $this->payments->receive($tenant, (int) $lease->building_id, [
            'amount' => Money::fmt($take),
            'date' => today()->toDateString(),
            'method' => self::HELD,
            'bill_id' => $bill->id,
            'lease_ids' => [$lease->id],
            'note' => 'Advance already held for '.$lease->lease_no,
        ], $user);
    }

    public function existing(Lease $lease): ?Bill
    {
        return Bill::query()->where('lease_id', $lease->id)->where('bill_kind', Bill::ADVANCE)->orderBy('id')->first();
    }

    private function shouldBill(Lease $lease): bool
    {
        return ! $lease->parent_lease_id
            && Money::cents($lease->advance_amount) > 0
            && in_array($lease->status, ['active', 'expired', 'terminated'], true)
            && ! $lease->settlement()->exists();
    }

    /** Deposit held that did not come from paying this advance bill, minus what already settled it. */
    private function heldOutsideBill(Lease $lease, Bill $bill): int
    {
        $fromBill = Money::cents(
            DepositTransaction::query()
                ->where('lease_id', $lease->id)
                ->where('type', 'received')
                ->where('note', 'like', self::NOTE.$bill->bill_no.'%')
                ->sum('amount')
        );
        $settled = Money::cents(
            PaymentAllocation::query()
                ->where('bill_id', $bill->id)
                ->whereHas('payment', fn ($q) => $q->where('status', 'received')->where('method', self::HELD))
                ->sum('amount')
        );

        return max(0, $lease->depositBalanceCents() - $fromBill - $settled);
    }
}
