<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;

/**
 * All lease state changes go through here so that the unit status,
 * the deposit ledger and the lease status can never drift apart.
 */
class LeaseService
{
    /** Unit statuses from which a lease may be started. */
    private const STARTABLE_UNIT = ['vacant', 'reserved'];

    /**
     * @param  array<string, mixed>  $data  validated lease attributes (status: draft|active)
     */
    public function create(array $data, User $user, ?Lease $parent = null): Lease
    {
        return DB::transaction(function () use ($data, $user, $parent) {
            if ($parent) {
                $parent = Lease::query()->lockForUpdate()->findOrFail($parent->id);
                if (! $parent->isHolding()) {
                    $this->fail('parent_lease_id', 'Only an active or expired lease can be renewed.');
                }
                $data['unit_id'] = $parent->unit_id;
                $data['tenant_id'] = $parent->tenant_id;
                $data['parent_lease_id'] = $parent->id;
            }

            $unit = Unit::query()->lockForUpdate()->findOrFail($data['unit_id']);
            $tenant = Tenant::findOrFail($data['tenant_id']);

            if ($tenant->blacklisted) {
                $this->fail('tenant_id', 'This tenant is blacklisted.');
            }

            if ($data['status'] === 'active') {
                $this->assertUnitAvailable($unit, $parent);
            }

            $lease = Lease::create($data + [
                'lease_no' => $this->nextNumber(),
                'building_id' => $unit->building_id,
                'created_by' => $user->id,
            ]);

            if ($lease->status === 'active') {
                $this->occupy($unit);
            }

            if ($parent) {
                $this->carryOverDeposit($parent, $lease);
                $parent->update(['status' => 'renewed']);
            }

            return $lease;
        });
    }

    /** Whether the unit, tenant and start date may still change: nothing billed or paid yet, and not a renewal. */
    public function partiesEditable(Lease $lease): bool
    {
        return ! $lease->parent_lease_id
            && ! Bill::query()->where('lease_id', $lease->id)->exists()
            && ! $lease->deposits()->exists();
    }

    /**
     * Correct a running or draft lease. Bills already made are not touched; a new rent on a
     * billed lease goes into the rent history.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Lease $lease, array $data, User $user): Lease
    {
        return DB::transaction(function () use ($lease, $data, $user) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);
            if (! in_array($lease->status, ['draft', ...Lease::HOLDING], true)) {
                $this->fail('status', 'A finished lease cannot be edited.');
            }

            $free = $this->partiesEditable($lease);
            $unitId = (int) ($data['unit_id'] ?? $lease->unit_id);
            $tenantId = (int) ($data['tenant_id'] ?? $lease->tenant_id);
            $start = Carbon::parse($data['start_date'] ?? $lease->start_date)->startOfDay();
            $end = Carbon::parse($data['end_date'])->startOfDay();
            $startChanged = ! $start->isSameDay($lease->start_date);

            if (! $free) {
                foreach (['unit_id' => $unitId !== (int) $lease->unit_id, 'tenant_id' => $tenantId !== (int) $lease->tenant_id, 'start_date' => $startChanged] as $field => $changed) {
                    if ($changed) {
                        $this->fail($field, 'This cannot be changed once the lease has bills or deposits, or is a renewal.');
                    }
                }
            }
            if ($end->lte($start)) {
                $this->fail('end_date', 'End date must be after the start date.');
            }
            $lastBilled = Bill::query()->where('lease_id', $lease->id)->where('status', '!=', 'cancelled')->max('billing_month');
            if ($lastBilled && ! $end->isSameDay($lease->end_date) && $end->format('Y-m') < $lastBilled) {
                $this->fail('end_date', "A bill already exists for {$lastBilled}. The end date cannot be before that month.");
            }
            if ($tenantId !== (int) $lease->tenant_id && Tenant::findOrFail($tenantId)->blacklisted) {
                $this->fail('tenant_id', 'This tenant is blacklisted.');
            }

            $status = $lease->status;
            if ($status === 'draft' && ($data['status'] ?? 'draft') === 'active') {
                $status = 'active';
            } elseif ($status === 'expired' && $end->gte(today())) {
                $status = 'active';
            }

            $unit = Unit::withTrashed()->lockForUpdate()->findOrFail($unitId);
            $moved = $unitId !== (int) $lease->unit_id;
            if (in_array($status, Lease::HOLDING, true) && ($moved || $lease->status === 'draft')) {
                // A renewal draft's unit is still held from the earlier lease.
                $this->assertUnitAvailable($unit, $lease->parent_lease_id ? $lease : null);
                if ($moved && $lease->isHolding()) {
                    $this->release((int) $lease->unit_id);
                }
                $this->occupy($unit);
            }

            $cycle = (int) $data['increment_cycle_months'];
            $next = $lease->next_increment_date;
            if ((float) $data['increment_pct'] <= 0) {
                $next = null;
            } elseif ($startChanged || ! $next || $cycle !== (int) $lease->increment_cycle_months) {
                $next = $start->copy()->addMonths($cycle);
                // A correction must not set off a run of back-dated increments.
                while ($lease->status !== 'draft' && $next->lte(today())) {
                    $next->addMonths($cycle);
                }
            }

            $newRent = round((float) $data['rent'], 2);
            $rentChanged = $newRent !== round((float) $lease->rent, 2);
            $history = Bill::query()->where('lease_id', $lease->id)->exists() || $lease->rentChanges()->exists();

            $lease->update([
                'unit_id' => $unitId,
                'building_id' => $unit->building_id,
                'tenant_id' => $tenantId,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'status' => $status,
                'next_increment_date' => $next?->format('Y-m-d'),
                'rent' => $rentChanged && ! $history ? $newRent : $lease->rent,
            ] + collect($data)->only([
                'service_charge', 'advance_amount', 'advance_adjust_rule', 'increment_pct', 'increment_cycle_months',
                'due_day', 'grace_days', 'notice_period_days', 'late_fee_rule', 'doc_url',
            ])->all());

            if ($rentChanged && $history) {
                // Bills read the rent of the first of the month, so start there unless a later change is in force.
                $from = today()->startOfMonth()->max($start);
                $latest = $lease->rentChanges()->whereDate('effective_on', '<=', today()->toDateString())->max('effective_on');
                if ($latest) {
                    $from = $from->max(Carbon::parse($latest)->startOfDay());
                }
                $this->changeRent($lease, $newRent, $from->format('Y-m-d'), 'Edited on the lease form', $user);
            }

            return $lease->fresh();
        });
    }

    /** Why a lease cannot be deleted, or null when it can. */
    public function deleteBlocker(Lease $lease): ?string
    {
        if (Lease::query()->where('parent_lease_id', $lease->id)->exists()) {
            return 'This lease was renewed. Delete the renewal first.';
        }
        if ($lease->settlement()->exists()) {
            return 'This lease has a move-out settlement and cannot be deleted.';
        }
        if (Bill::query()->where('lease_id', $lease->id)->exists()) {
            return Bill::query()->where('lease_id', $lease->id)->where('status', '!=', 'draft')->exists()
                ? 'This lease has issued bills and cannot be deleted. Use move-out or terminate instead.'
                : 'This lease has draft bills. Discard them first, then delete the lease.';
        }
        $carried = $this->carriedIn($lease);
        if ($lease->deposits()->when($carried, fn ($q) => $q->whereKeyNot($carried->id))->exists()) {
            return 'This lease has deposit entries and cannot be deleted. Use move-out or terminate instead.';
        }

        return null;
    }

    /** Remove a lease entered by mistake. Deleting a renewal brings the earlier lease back. */
    public function delete(Lease $lease): void
    {
        DB::transaction(function () use ($lease) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);
            if ($blocker = $this->deleteBlocker($lease)) {
                $this->fail('lease', $blocker);
            }

            $parent = $lease->parent_lease_id ? Lease::query()->lockForUpdate()->find($lease->parent_lease_id) : null;
            if ($parent && ($in = $this->carriedIn($lease))) {
                $parent->deposits()->where('type', 'adjusted')->where('method', 'transfer')
                    ->where('note', "Carried to {$lease->lease_no}")->get()->each->delete();
                $in->delete();
            }

            $lease->rentChanges()->get()->each->delete();
            $lease->charges()->get()->each->delete();
            $lease->delete();

            if ($parent) {
                $parent->update(['status' => $parent->end_date->lt(today()) ? 'expired' : 'active']);
            } elseif ($lease->isHolding()) {
                $this->release((int) $lease->unit_id);
            }
        });
    }

    private function carriedIn(Lease $lease): ?DepositTransaction
    {
        $parentNo = $lease->parent_lease_id ? Lease::query()->whereKey($lease->parent_lease_id)->value('lease_no') : null;

        return $parentNo
            ? $lease->deposits()->where('type', 'received')->where('method', 'transfer')->where('note', "Carried from {$parentNo}")->first()
            : null;
    }

    private function release(int $unitId): void
    {
        Unit::query()->whereKey($unitId)->where('status', 'occupied')->first()
            ?->update(['status' => 'vacant', 'vacant_since' => today()->toDateString()]);
    }

    public function activate(Lease $lease): Lease
    {
        return DB::transaction(function () use ($lease) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if ($lease->status !== 'draft') {
                $this->fail('status', 'Only a draft lease can be activated.');
            }

            $unit = Unit::query()->lockForUpdate()->findOrFail($lease->unit_id);
            $this->assertUnitAvailable($unit, null);

            $lease->update(['status' => 'active']);
            $this->occupy($unit);

            return $lease;
        });
    }

    public function terminate(Lease $lease, Carbon $date, ?string $reason): Lease
    {
        return DB::transaction(function () use ($lease, $date, $reason) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if (! $lease->isHolding()) {
                $this->fail('status', 'Only an active or expired lease can be terminated.');
            }
            if ($date->lt($lease->start_date)) {
                $this->fail('terminated_at', 'Move-out date cannot be before the lease start date.');
            }

            $lease->update(['status' => 'terminated', 'terminated_at' => $date->toDateString(), 'termination_reason' => $reason]);

            Unit::query()->whereKey($lease->unit_id)->update([
                'status' => 'vacant',
                'vacant_since' => $date->toDateString(),
            ]);

            return $lease;
        });
    }

    /** @param array{type: string, amount: numeric-string|float|int, date: string, method?: ?string, note?: ?string} $data */
    public function recordDeposit(Lease $lease, array $data, User $user): DepositTransaction
    {
        return DB::transaction(function () use ($lease, $data, $user) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if ($lease->status === 'renewed') {
                $this->fail('type', 'This lease was renewed; the deposit ledger continues on the new lease.');
            }

            $cents = (int) round(((float) $data['amount']) * 100);
            if ($data['type'] !== 'received' && $cents > $lease->depositBalanceCents()) {
                $this->fail('amount', 'Amount exceeds the deposit currently held.');
            }

            $deposit = $lease->deposits()->create($data + ['created_by' => $user->id]);
            if (($data['type'] ?? '') === 'received') {
                app(AdvanceBillService::class)->settleFromHeld($lease->fresh(), $user);
            }

            return $deposit;
        });
    }

    // ---- notice of move-out ---------------------------------------------------------------

    /** @param array{given_on: string, move_out_on: string, note?: ?string} $data */
    public function giveNotice(Lease $lease, array $data): Lease
    {
        return DB::transaction(function () use ($lease, $data) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if (! $lease->isHolding()) {
                $this->fail('status', 'Notice can only be recorded for an active or expired lease.');
            }

            $given = Carbon::parse($data['given_on']);
            $out = Carbon::parse($data['move_out_on']);
            if ($out->lt($given)) {
                $this->fail('move_out_on', 'The move-out date cannot be before the notice date.');
            }

            $lease->update(['notice_given_on' => $given->toDateString(), 'planned_move_out' => $out->toDateString(), 'notice_note' => $data['note'] ?? null]);

            return $lease;
        });
    }

    public function cancelNotice(Lease $lease): Lease
    {
        $lease->update(['notice_given_on' => null, 'planned_move_out' => null, 'notice_note' => null]);

        return $lease;
    }

    // ---- non-money term corrections -------------------------------------------------------

    /**
     * Correct due day / grace / late fee / doc URL on a live lease (not rent — use changeRent).
     * Draft leases may also correct end_date.
     *
     * @param  array{due_day: int, grace_days: int, late_fee_rule?: ?array{type: string, value: float}, doc_url?: ?string, end_date?: ?string}  $data
     */
    public function updateTerms(Lease $lease, array $data): Lease
    {
        return DB::transaction(function () use ($lease, $data) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if (in_array($lease->status, ['terminated', 'renewed'], true)) {
                $this->fail('status', 'Terms of a finished lease cannot be changed.');
            }

            $update = [
                'due_day' => (int) $data['due_day'],
                'grace_days' => (int) $data['grace_days'],
                'late_fee_rule' => $data['late_fee_rule'] ?? null,
                'doc_url' => $data['doc_url'] ?? null,
            ];

            if (array_key_exists('end_date', $data) && $data['end_date'] !== null && $data['end_date'] !== '') {
                if ($lease->status !== 'draft') {
                    $this->fail('end_date', 'End date can only be corrected on a draft lease.');
                }
                $end = Carbon::parse($data['end_date'])->startOfDay();
                if ($end->lte($lease->start_date)) {
                    $this->fail('end_date', 'End date must be after the start date.');
                }
                $update['end_date'] = $end->toDateString();
            }

            $lease->update($update);

            return $lease;
        });
    }

    // ---- rent changes ---------------------------------------------------------------------

    /** A manual change from a given day. Bills already issued are not touched. */
    public function changeRent(Lease $lease, float|int|string $newRent, string $effectiveOn, ?string $note, User $user, string $kind = 'manual', ?float $pct = null): Lease
    {
        return DB::transaction(function () use ($lease, $newRent, $effectiveOn, $note, $user, $kind, $pct) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);

            if (! in_array($lease->status, ['draft', 'active', 'expired'], true)) {
                $this->fail('status', 'The rent of a finished lease cannot be changed.');
            }

            $date = Carbon::parse($effectiveOn)->startOfDay();
            if ($date->lt($lease->start_date)) {
                $this->fail('effective_on', 'The new rent cannot start before the lease does.');
            }
            $new = round((float) $newRent, 2);
            if ($new < 0) {
                $this->fail('new_rent', 'Rent cannot be negative.');
            }

            $old = (float) $lease->rentOn($date->copy()->subDay()->max($lease->start_date));
            $lease->rentChanges()->whereDate('effective_on', $date->toDateString())->delete();   // one change per day: the last one wins

            $lease->rentChanges()->create([
                'effective_on' => $date->toDateString(), 'old_rent' => $old, 'new_rent' => $new,
                'pct' => $pct ?? ($old > 0 ? round(($new - $old) / $old * 100, 2) : null), 'kind' => $kind, 'note' => $note, 'created_by' => $user->id,
            ]);

            return $this->syncRent($lease);
        });
    }

    /** Keep the rent shown on the lease equal to the rent of today. */
    public function syncRent(Lease $lease, ?Carbon $today = null): Lease
    {
        $current = $lease->rentOn($today ?? today());
        if ((float) $current !== (float) $lease->rent) {
            $lease->update(['rent' => $current]);
        }

        return $lease;
    }

    /**
     * Daily job: apply the yearly increment of every lease whose date has come (all missed cycles too),
     * and bring future-dated manual changes into force.
     *
     * @return int number of increments applied
     */
    public function applyIncrements(?Carbon $today = null): int
    {
        $today = ($today ?? today())->copy()->startOfDay();
        $applied = 0;

        Lease::query()->whereIn('status', Lease::HOLDING)->where('increment_pct', '>', 0)->whereNotNull('next_increment_date')
            ->whereDate('next_increment_date', '<=', $today->toDateString())->get()
            ->each(function (Lease $lease) use ($today, &$applied) {
                DB::transaction(function () use ($lease, $today, &$applied) {
                    $lease = Lease::query()->lockForUpdate()->findOrFail($lease->id);
                    $next = $lease->next_increment_date?->copy();
                    $pct = (float) $lease->increment_pct;

                    while ($next && $next->lte($today) && $next->lte($lease->end_date)) {
                        $old = (float) $lease->rentOn($next->copy()->subDay());
                        $lease->rentChanges()->whereDate('effective_on', $next->toDateString())->delete();
                        $lease->rentChanges()->create([
                            'effective_on' => $next->toDateString(), 'old_rent' => $old, 'new_rent' => round($old * (1 + $pct / 100)),
                            'pct' => $pct, 'kind' => 'increment', 'note' => 'Yearly increment',
                        ]);
                        $next = $next->copy()->addMonths((int) $lease->increment_cycle_months);
                        $applied++;
                    }

                    $lease->update(['next_increment_date' => $next?->toDateString()]);
                });
            });

        // future-dated manual changes that have now come into force
        Lease::query()->whereIn('status', Lease::HOLDING)->whereHas('rentChanges')->get()->each(fn (Lease $l) => $this->syncRent($l, $today));

        return $applied;
    }

    private function assertUnitAvailable(Unit $unit, ?Lease $renewing): void
    {
        $holding = Lease::query()
            ->where('unit_id', $unit->id)
            ->whereIn('status', Lease::HOLDING)
            ->when($renewing, fn ($q) => $q->whereKeyNot($renewing->id))
            ->exists();

        $statusOk = $renewing
            ? $unit->status === 'occupied'
            : in_array($unit->status, self::STARTABLE_UNIT, true);

        if ($holding || ! $statusOk) {
            $this->fail('unit_id', 'This unit is not available for a new lease.');
        }
    }

    private function occupy(Unit $unit): void
    {
        $unit->update(['status' => 'occupied', 'vacant_since' => null]);
    }

    private function carryOverDeposit(Lease $parent, Lease $child): void
    {
        $cents = $parent->depositBalanceCents();
        if ($cents <= 0) {
            return;
        }

        $amount = number_format($cents / 100, 2, '.', '');
        $date = $child->start_date->toDateString();

        $parent->deposits()->create(['type' => 'adjusted', 'method' => 'transfer', 'amount' => $amount, 'date' => $date, 'note' => "Carried to {$child->lease_no}", 'created_by' => $child->created_by]);
        $child->deposits()->create(['type' => 'received', 'method' => 'transfer', 'amount' => $amount, 'date' => $date, 'note' => "Carried from {$parent->lease_no}", 'created_by' => $child->created_by]);
    }

    private function nextNumber(): string
    {
        $prefix = 'LS-'.now()->format('Y').'-';

        $last = Lease::query()->where('lease_no', 'like', $prefix.'%')->orderByDesc('lease_no')->value('lease_no');
        $seq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
