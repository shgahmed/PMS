<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Cheque;
use Modules\Core\Services\ChequeService;
use Modules\Core\Services\NumberSeries;
use Modules\Rental\Events\PaymentReceived;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\PaymentAllocation;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Support\Money;

class PaymentService
{
    public function __construct(private readonly NumberSeries $numbers) {}

    /**
     * Receive money from a tenant. It is allocated oldest-due-first (a chosen bill first),
     * anything left over is kept as advance credit and used automatically on the next issued bill.
     *
     * @param  array{amount: numeric-string|float|int, date: string, method: string, ref_no?: ?string, note?: ?string, bill_id?: ?int, lease_ids?: list<int>}  $data
     */
    public function receive(Tenant $tenant, int $buildingId, array $data, ?User $user = null): Payment
    {
        $cents = Money::cents($data['amount']);
        if ($cents <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }

        return DB::transaction(function () use ($tenant, $buildingId, $data, $user, $cents) {
            $payment = Payment::create([
                'receipt_no' => $this->numbers->next('receipt', Carbon::parse($data['date'])),
                'building_id' => $buildingId,
                'tenant_id' => $tenant->id,
                'date' => $data['date'],
                'amount' => Money::fmt($cents),
                'method' => $data['method'],
                'ref_no' => $data['ref_no'] ?? null,
                'note' => $data['note'] ?? null,
                'collected_by' => $user?->id,
                'status' => 'received',
            ]);

            // a cheque goes into the register so that someone follows it to the bank (and takes the receipt back if it bounces)
            if ($data['method'] === 'cheque') {
                if (! $user) {
                    throw ValidationException::withMessages(['method' => 'A staff user must receive a cheque payment.']);
                }
                app(ChequeService::class)->create([
                    'direction' => 'received', 'cheque_no' => $data['ref_no'] ?? null, 'party_name' => $tenant->name, 'amount' => Money::fmt($cents),
                    'cheque_date' => $data['date'], 'building_id' => $buildingId, 'note' => 'Receipt '.$payment->receipt_no,
                    'source_type' => 'rental_payment', 'source_id' => $payment->id,
                ], $user);
            }

            $bills = Bill::query()
                ->where('tenant_id', $tenant->id)->where('building_id', $buildingId)
                ->whereIn('status', Bill::OPEN)->where('balance', '>', 0)
                ->when(! empty($data['lease_ids']), fn ($q) => $q->whereIn('lease_id', $data['lease_ids']))   // e.g. a deposit used for one lease only
                ->lockForUpdate()
                ->orderByRaw('case when id = ? then 0 else 1 end', [(int) ($data['bill_id'] ?? 0)])
                ->orderBy('due_date')->orderBy('id')
                ->get();

            $remaining = $cents;
            foreach ($bills as $bill) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, Money::cents($bill->balance));
                $this->allocate($payment, $bill, $take);
                $remaining -= $take;
            }

            $payment->update([
                'allocated_amount' => Money::fmt($cents - $remaining),
                'advance_credit' => Money::fmt($remaining),
            ]);

            $received = $payment->fresh();
            DB::afterCommit(fn () => event(new PaymentReceived($received)));

            return $received;
        });
    }

    /** Use any advance credit the tenant holds (same building) to pay a freshly issued bill. */
    public function applyCreditToBill(Bill $bill): void
    {
        $credits = Payment::query()
            ->where('tenant_id', $bill->tenant_id)->where('building_id', $bill->building_id)
            ->where('status', 'received')->where('advance_credit', '>', 0)
            ->lockForUpdate()->orderBy('date')->orderBy('id')->get();

        $balance = Money::cents($bill->balance);
        foreach ($credits as $payment) {
            if ($balance <= 0) {
                break;
            }
            $take = min($balance, Money::cents($payment->advance_credit));
            $this->allocate($payment, $bill, $take);
            $payment->update([
                'allocated_amount' => Money::fmt(Money::cents($payment->allocated_amount) + $take),
                'advance_credit' => Money::fmt(Money::cents($payment->advance_credit) - $take),
            ]);
            $balance -= $take;
        }

        $this->recalculate($bill);
    }

    public function reverse(Payment $payment, string $reason, User $user): Payment
    {
        return DB::transaction(function () use ($payment, $reason, $user) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === 'reversed') {
                throw ValidationException::withMessages(['status' => 'This payment is already reversed.']);
            }

            $payment->update([
                'status' => 'reversed', 'advance_credit' => 0,
                'reversed_by' => $user->id, 'reversed_at' => now(), 'reversed_reason' => $reason,
            ]);

            foreach (Bill::whereIn('id', $payment->allocations()->pluck('bill_id'))->lockForUpdate()->get() as $bill) {
                $this->recalculate($bill);
            }

            // a cheque still on its way for a receipt that no longer stands is no longer expected
            Cheque::query()->where('source_type', 'rental_payment')->where('source_id', $payment->id)->whereIn('status', Cheque::LIVE)
                ->get()->each(fn (Cheque $c) => $c->update(['status' => 'cancelled', 'status_date' => today()->toDateString()]));

            return $payment;
        });
    }

    /** Paid / balance / status are always derived from non-reversed allocations. */
    public function recalculate(Bill $bill): Bill
    {
        $paid = Money::cents(
            PaymentAllocation::query()
                ->where('bill_id', $bill->id)
                ->whereHas('payment', fn ($q) => $q->where('status', '!=', 'reversed'))
                ->sum('amount')
        );
        $total = Money::cents($bill->total);
        $balance = max(0, $total - $paid);

        if (in_array($bill->status, ['draft', 'cancelled'], true)) {
            return $bill;
        }

        $bill->update([
            'paid_amount' => Money::fmt($paid),
            'balance' => Money::fmt($balance),
            'status' => $balance === 0 ? 'paid' : ($paid > 0 ? 'partial' : 'issued'),
        ]);

        return $bill;
    }

    private function allocate(Payment $payment, Bill $bill, int $cents): void
    {
        if ($cents <= 0) {
            return;
        }

        PaymentAllocation::create(['payment_id' => $payment->id, 'bill_id' => $bill->id, 'amount' => Money::fmt($cents)]);
        $this->recalculate($bill->refresh());
    }
}
