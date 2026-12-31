<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Services\NumberSeries;
use Modules\Rental\Events\BillIssued;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Support\Money;

class BillingService
{
    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly PaymentService $payments,
        private readonly UtilityService $utilities,
    ) {}

    /** @return array{created: int, skipped: int} */
    public function generateForBuilding(Building $building, string $month, User $user): array
    {
        [$start, $end] = $this->monthBounds($month);

        $leases = Lease::query()
            ->where('building_id', $building->id)
            ->whereIn('status', ['active', 'expired', 'terminated', 'renewed'])
            ->whereDate('start_date', '<=', $end)
            ->get()
            ->filter(fn (Lease $l) => $this->effectiveEnd($l)->gte($start));

        $created = $skipped = 0;
        foreach ($leases as $lease) {
            $this->generateForLease($lease, $month, $user) ? $created++ : $skipped++;
        }

        return compact('created', 'skipped');
    }

    /**
     * One draft per active tenant for the month. Rent comes from the lease in force,
     * including a renewal lease and any later rent change. A tenant who already has
     * a bill for the month is left alone.
     *
     * @return array{created: int, skipped: int}
     */
    public function generateMonthly(Building $building, string $month, User $user): array
    {
        [$start, $end] = $this->monthBounds($month);

        $leases = Lease::query()
            ->where('building_id', $building->id)
            ->whereIn('status', Lease::HOLDING)
            ->whereDate('start_date', '<=', $end)
            ->orderBy('id')
            ->get()
            ->filter(fn (Lease $lease) => $this->effectiveEnd($lease)->gte($start));

        $created = $skipped = 0;
        $seenTenants = [];
        foreach ($leases as $lease) {
            if (isset($seenTenants[$lease->tenant_id])) {
                $skipped++;
                continue;
            }
            $seenTenants[$lease->tenant_id] = true;

            $already = Bill::query()
                ->monthly()
                ->where('building_id', $building->id)
                ->where('tenant_id', $lease->tenant_id)
                ->where('billing_month', $month)
                ->where('status', '!=', 'cancelled')
                ->exists();

            if ($already || ! $this->generateForLease($lease, $month, $user)) {
                $skipped++;
                continue;
            }

            $created++;
        }

        return compact('created', 'skipped');
    }

    /**
     * Draft bill for one tenant in one building and month.
     *
     * @return array{created: int, duplicate: bool, bill: ?Bill}
     */
    public function generateForTenant(Building $building, int $tenantId, string $month, User $user): array
    {
        $existing = Bill::query()
            ->monthly()
            ->where('building_id', $building->id)
            ->where('tenant_id', $tenantId)
            ->where('billing_month', $month)
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->first();

        if ($existing) {
            return ['created' => 0, 'duplicate' => true, 'bill' => $existing];
        }

        [$start, $end] = $this->monthBounds($month);
        $leases = Lease::query()
            ->where('building_id', $building->id)
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['active', 'expired', 'terminated', 'renewed'])
            ->whereDate('start_date', '<=', $end)
            ->get()
            ->filter(fn (Lease $lease) => $this->effectiveEnd($lease)->gte($start));

        $created = 0;
        $bill = null;
        foreach ($leases as $lease) {
            $made = $this->generateForLease($lease, $month, $user);
            if ($made) {
                $created++;
                $bill ??= $made;
            }
        }

        return ['created' => $created, 'duplicate' => false, 'bill' => $bill];
    }

    /** Returns null when a bill for this lease + month already exists. */
    public function generateForLease(Lease $lease, string $month, User $user): ?Bill
    {
        [$start, $end] = $this->monthBounds($month);

        return DB::transaction(function () use ($lease, $month, $user, $start, $end) {
            if (Bill::where('lease_id', $lease->id)->monthly()->where('billing_month', $month)->exists()) {
                return null;
            }

            $from = $lease->start_date->copy()->max($start);
            $to = $this->effectiveEnd($lease)->copy()->min($end);
            $days = (int) $from->diffInDays($to) + 1;
            $daysInMonth = $start->daysInMonth;
            $prorate = fn (int $cents) => $days >= $daysInMonth ? $cents : (int) round($cents * $days / $daysInMonth);
            $suffix = $days >= $daysInMonth ? '' : " ({$days}/{$daysInMonth} days)";

            $bill = Bill::create([
                'building_id' => $lease->building_id,
                'unit_id' => $lease->unit_id,
                'lease_id' => $lease->id,
                'tenant_id' => $lease->tenant_id,
                'billing_month' => $month,
                'bill_kind' => Bill::MONTHLY,
                'due_date' => $start->copy()->day(min($lease->due_day, $daysInMonth))->toDateString(),
                'status' => 'draft',
                'created_by' => $user->id,
            ]);

            $rent = $prorate(Money::cents($lease->rentOn($start)));
            $bill->items()->create(['kind' => 'rent', 'description' => 'House rent'.$suffix, 'qty' => 1, 'rate' => Money::fmt($rent), 'amount' => Money::fmt($rent)]);

            if (Money::cents($lease->service_charge) > 0) {
                $sc = $prorate(Money::cents($lease->service_charge));
                $bill->items()->create(['kind' => 'service', 'description' => 'Service charge'.$suffix, 'qty' => 1, 'rate' => Money::fmt($sc), 'amount' => Money::fmt($sc)]);
            }

            foreach ($lease->charges()->with('chargeType')->get() as $charge) {
                $amt = $prorate(Money::cents($charge->amount));
                if ($amt > 0) {
                    $bill->items()->create(['charge_type_id' => $charge->charge_type_id, 'kind' => 'charge', 'description' => $charge->chargeType->name.$suffix, 'qty' => 1, 'rate' => Money::fmt($amt), 'amount' => Money::fmt($amt)]);
                }
            }

            $this->utilities->addBillItems($bill, $lease);
            $this->addLateFeeItems($bill, $lease, $month);

            $bill->previous_due = Money::fmt($this->previousDueCents($lease, $month));
            $this->recalculateDraft($bill);

            return $bill->fresh();
        });
    }

    /** Draft only: adjust discount / due date / notes, then totals are recomputed. */
    public function updateDraft(Bill $bill, array $data): Bill
    {
        return DB::transaction(function () use ($bill, $data) {
            $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            $this->assertStatus($bill, ['draft'], 'Only a draft bill can be edited.');

            foreach ($data['items'] ?? [] as $row) {
                $item = $bill->items()->whereKey($row['id'])->first();
                if (! $item) {
                    throw ValidationException::withMessages(['items' => 'That bill line does not belong to this draft.']);
                }
                $amount = Money::fmt(Money::cents($row['amount']));
                $item->update(['amount' => $amount, 'rate' => $amount]);
            }

            $bill->fill(array_intersect_key($data, array_flip(['discount', 'due_date', 'notes'])));
            if (Money::cents($bill->discount) > $this->itemsTotalCents($bill)) {
                throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the bill total.']);
            }
            $this->recalculateDraft($bill);

            return $bill;
        });
    }

    /**
     * Draft only: pick up meter readings that were entered after the draft was made
     * (or a tariff that was set later). Readings already on the bill are not charged twice.
     */
    public function refreshUtilities(Bill $bill): int
    {
        return DB::transaction(function () use ($bill) {
            $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            $this->assertStatus($bill, ['draft'], 'Only a draft bill can be refreshed.');
            if ($bill->isAdvance()) {
                throw ValidationException::withMessages(['status' => 'An advance bill has no meter readings.']);
            }

            $added = $this->utilities->addBillItems($bill, $bill->lease()->firstOrFail());
            if ($added > 0) {
                $this->recalculateDraft($bill);
            }

            return $added;
        });
    }

    public function issue(Bill $bill): Bill
    {
        return DB::transaction(function () use ($bill) {
            $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            $this->assertStatus($bill, ['draft'], 'Only a draft bill can be issued.');

            // Late fees: charge each older bill at most once, even if two drafts were prepared.
            foreach ($bill->items()->where('kind', 'late_fee')->get() as $item) {
                $ref = $item->ref_bill_id ? Bill::query()->lockForUpdate()->find($item->ref_bill_id) : null;
                if (! $ref || $ref->late_fee_assessed || ! in_array($ref->status, Bill::OPEN, true)) {
                    $item->delete();
                } else {
                    $ref->update(['late_fee_assessed' => true]);
                }
            }
            $this->recalculateDraft($bill);

            $bill->update([
                'bill_no' => $this->numbers->next('invoice'),
                'issue_date' => today()->toDateString(),
                'is_locked' => true,
                'status' => 'issued',
            ]);

            $this->payments->applyCreditToBill($bill);

            $issued = $bill->fresh();
            DB::afterCommit(fn () => event(new BillIssued($issued)));   // tell the tenant only once the bill is really saved

            return $issued;
        });
    }

    public function issueDrafts(Building $building, string $month): int
    {
        $ids = Bill::where('building_id', $building->id)->where('billing_month', $month)->where('status', 'draft')->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $this->issue(Bill::findOrFail($id));
        }

        return $ids->count();
    }

    public function discard(Bill $bill): void
    {
        DB::transaction(function () use ($bill) {
            $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            $this->assertStatus($bill, ['draft'], 'Only a draft bill can be discarded.');
            $bill->delete(); // items cascade; nothing else references a draft
        });
    }

    public function cancel(Bill $bill): Bill
    {
        return DB::transaction(function () use ($bill) {
            $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
            $this->assertStatus($bill, ['issued'], 'Only an issued bill without payments can be cancelled.');

            if ($bill->allocations()->whereHas('payment', fn ($q) => $q->where('status', '!=', 'reversed'))->exists()) {
                throw ValidationException::withMessages(['status' => 'This bill has payments. Reverse them first.']);
            }

            $bill->update(['status' => 'cancelled', 'balance' => 0]);

            return $bill;
        });
    }

    // ---------------------------------------------------------------------

    private function addLateFeeItems(Bill $bill, Lease $lease, string $month): void
    {
        $rule = $lease->late_fee_rule;
        if (! $rule || empty($rule['type'])) {
            return;
        }

        $overdue = Bill::query()
            ->monthly()
            ->where('lease_id', $lease->id)
            ->whereIn('status', Bill::OPEN)
            ->where('late_fee_assessed', false)
            ->where('billing_month', '<', $month)
            ->get()
            ->filter(fn (Bill $b) => $b->due_date->copy()->addDays($lease->grace_days)->lt(today()));

        foreach ($overdue as $old) {
            $daysLate = max(1, (int) $old->due_date->copy()->addDays($lease->grace_days)->diffInDays(today()));
            $valueCents = Money::cents($rule['value'] ?? 0);

            $fee = match ($rule['type']) {
                'flat' => $valueCents,
                'percent' => (int) round(Money::cents($old->balance) * ((float) $rule['value']) / 100),
                'per_day' => $valueCents * $daysLate,
                default => 0,
            };

            if ($fee > 0) {
                $bill->items()->create([
                    'kind' => 'late_fee', 'ref_bill_id' => $old->id,
                    'description' => "Late fee ({$old->billing_month})",
                    'qty' => 1, 'rate' => Money::fmt($fee), 'amount' => Money::fmt($fee),
                ]);
            }
        }
    }

    private function previousDueCents(Lease $lease, string $month): int
    {
        return Money::cents(
            Bill::where('lease_id', $lease->id)->monthly()->whereIn('status', Bill::OPEN)->where('billing_month', '<', $month)->sum('balance')
        );
    }

    private function itemsTotalCents(Bill $bill): int
    {
        return Money::cents($bill->items()->sum('amount'));
    }

    private function recalculateDraft(Bill $bill): void
    {
        $late = Money::cents($bill->items()->where('kind', 'late_fee')->sum('amount'));
        $other = Money::cents($bill->items()->where('kind', '!=', 'late_fee')->sum('amount'));
        $total = max(0, $other + $late - Money::cents($bill->discount));

        $bill->fill([
            'subtotal' => Money::fmt($other),
            'late_fee' => Money::fmt($late),
            'total' => Money::fmt($total),
            'balance' => Money::fmt($total),
            'paid_amount' => 0,
        ])->save();
    }

    /** @param list<string> $allowed */
    private function assertStatus(Bill $bill, array $allowed, string $message): void
    {
        if (! in_array($bill->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function monthBounds(string $month): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();

        return [$start, $start->copy()->endOfMonth()->startOfDay()];
    }

    private function effectiveEnd(Lease $lease): Carbon
    {
        // an expired lease is still holding the unit (tenant staying on) until terminated or renewed
        if ($lease->status === 'expired' && ! $lease->terminated_at) {
            return now()->addYears(50)->startOfDay();
        }

        return ($lease->terminated_at ?? $lease->end_date)->copy();
    }
}
