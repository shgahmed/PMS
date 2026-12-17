<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\Measurement;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\RaBill;
use Modules\Construction\Models\WoBill;
use Modules\Construction\Models\WoItem;
use Modules\Construction\Models\WorkOrder;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\NumberSeries;
use Modules\Core\Services\VendorBillService;

/**
 * Contractor work: work order -> measurement (certified by an engineer) -> running-account (RA) bill -> supplier bill -> payment.
 *
 *   RA bill  = work certified up to now - what earlier bills already took
 *              less advance recovery, retention, tax at source, material we gave, and any other deduction.
 *   The approved bill becomes a Core supplier bill, so it is paid (and shows in payables / the contractor's ledger) like any other.
 */
class WorkOrderService
{
    public function __construct(private readonly NumberSeries $numbers, private readonly VendorBillService $bills) {}

    // ───────────────────────── work order ─────────────────────────

    /** @param  array<string, mixed>  $data  vendor_id, title, type, phase_id?, start_date?, end_date?, advance_percent?, retention_percent?, tax_percent?, terms?, items: list<{description, unit?, qty, rate, boq_item_id?}> */
    public function save(Project $project, array $data, User $user, ?WorkOrder $wo = null): WorkOrder
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'This project is not running, so no new work order can be made.']);
        }

        return DB::transaction(function () use ($project, $data, $user, $wo) {
            if ($wo) {
                $wo = WorkOrder::query()->lockForUpdate()->findOrFail($wo->id);
                if ($wo->project_id !== $project->id) {
                    abort(404);
                }
                if (! $wo->isEditable()) {
                    throw ValidationException::withMessages(['status' => 'Only a draft or rejected work order can be changed.']);
                }
            }

            $vendor = Vendor::find((int) ($data['vendor_id'] ?? 0));
            if (! $vendor || ! $vendor->is_active) {
                throw ValidationException::withMessages(['vendor_id' => 'Choose an active contractor.']);
            }
            $phaseId = ! empty($data['phase_id']) ? (int) $data['phase_id'] : null;
            if ($phaseId && ! Phase::query()->where('project_id', $project->id)->whereKey($phaseId)->exists()) {
                throw ValidationException::withMessages(['phase_id' => 'Choose a phase of this project.']);
            }
            $type = $data['type'] ?? 'item_rate';
            if (! in_array($type, WorkOrder::TYPES, true)) {
                throw ValidationException::withMessages(['type' => 'Choose a type.']);
            }
            if (! empty($data['start_date']) && ! empty($data['end_date']) && Carbon::parse($data['end_date'])->lt(Carbon::parse($data['start_date']))) {
                throw ValidationException::withMessages(['end_date' => 'The end date is before the start date.']);
            }

            [$items, $total] = $this->cleanItems($project, $type, $data['items'] ?? []);
            $fields = [
                'vendor_id' => $vendor->id, 'phase_id' => $phaseId, 'title' => $data['title'], 'type' => $type,
                'start_date' => $data['start_date'] ?? null, 'end_date' => $data['end_date'] ?? null,
                'advance_percent' => round((float) ($data['advance_percent'] ?? 0), 2),
                'retention_percent' => round((float) ($data['retention_percent'] ?? 0), 2),
                'tax_percent' => round((float) ($data['tax_percent'] ?? 0), 2),
                'terms' => $data['terms'] ?? null, 'total' => $total,
            ];

            if ($wo) {
                $wo->update($fields + ['status' => 'draft', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null]);
                $wo->items()->delete();
            } else {
                $wo = WorkOrder::create($fields + [
                    'wo_no' => $this->numbers->next('work_order', now()), 'project_id' => $project->id, 'status' => 'draft', 'created_by' => $user->id,
                ]);
            }
            foreach ($items as $i => $item) {
                $wo->items()->create($item + ['seq' => $i + 1]);
            }

            return $wo->refresh();
        });
    }

    /** @return array{0: list<array<string, mixed>>, 1: float} */
    private function cleanItems(Project $project, string $type, array $raw): array
    {
        if ($raw === []) {
            throw ValidationException::withMessages(['items' => 'Add at least one item of work.']);
        }
        $boqIds = BoqItem::query()->where('project_id', $project->id)->pluck('id')->all();

        $out = [];
        $total = 0.0;
        foreach (array_values($raw) as $i => $row) {
            $desc = trim((string) ($row['description'] ?? ''));
            if ($desc === '') {
                throw ValidationException::withMessages(["items.$i.description" => 'Describe the work.']);
            }
            $lump = $type === 'lump_sum';
            $qty = $lump ? 1.0 : round((float) ($row['qty'] ?? 0), 3);
            $rate = round((float) ($row['rate'] ?? 0), 4);
            if ($qty <= 0) {
                throw ValidationException::withMessages(["items.$i.qty" => 'Quantity must be more than zero.']);
            }
            if ($rate < 0) {
                throw ValidationException::withMessages(["items.$i.rate" => 'The rate cannot be negative.']);
            }
            $boq = ! empty($row['boq_item_id']) ? (int) $row['boq_item_id'] : null;
            if ($boq && ! in_array($boq, $boqIds, true)) {
                throw ValidationException::withMessages(["items.$i.boq_item_id" => 'Choose a BOQ item of this project.']);
            }
            $amount = round($qty * $rate, 2);
            $total += $amount;
            $out[] = [
                'description' => $desc, 'unit' => $lump ? 'LS' : (($row['unit'] ?? '') ?: 'LS'), 'qty' => $qty, 'rate' => $rate, 'amount' => $amount, 'boq_item_id' => $boq,
            ];
        }

        return [$out, round($total, 2)];
    }

    public function submit(WorkOrder $wo, User $user): WorkOrder
    {
        return DB::transaction(function () use ($wo, $user) {
            $wo = WorkOrder::query()->lockForUpdate()->findOrFail($wo->id);
            if (! $wo->isEditable() || (float) $wo->total <= 0 || ! $wo->items()->exists()) {
                throw ValidationException::withMessages(['status' => 'Only a work order with items and a value, that was not sent yet, can be sent.']);
            }
            $wo->update(['status' => 'submitted', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null]);
            $this->tellManager($wo->project, $user, new Alert('cons_workorder', 'warn',
                ['building' => $wo->project->name, 'no' => $wo->wo_no],
                "/construction/projects/{$wo->project_id}/workorders/{$wo->id}", "cons_wo:{$wo->id}", $wo->project->building_id));

            return $wo->refresh();
        });
    }

    public function decide(WorkOrder $wo, bool $approve, ?string $note, User $by): WorkOrder
    {
        return DB::transaction(function () use ($wo, $approve, $note, $by) {
            $wo = WorkOrder::query()->lockForUpdate()->with('project')->findOrFail($wo->id);
            if ($wo->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only a work order that was sent can be decided.']);
            }
            if (! $approve && ! trim((string) $note)) {
                throw ValidationException::withMessages(['note' => 'Tell why it is rejected.']);
            }
            $wo->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

            if ($approve && (float) $wo->advance_percent > 0) {
                $this->makeBill($wo, 'advance', $this->advanceAmount($wo), "Advance {$wo->wo_no}", $by, today());
            }

            return $wo->refresh();
        });
    }

    public function cancel(WorkOrder $wo): WorkOrder
    {
        return DB::transaction(function () use ($wo) {
            $wo = WorkOrder::query()->lockForUpdate()->findOrFail($wo->id);
            if (in_array($wo->status, ['completed', 'cancelled'], true)) {
                throw ValidationException::withMessages(['status' => 'This work order is already finished.']);
            }
            if ($wo->raBills()->whereIn('status', ['draft', 'submitted', 'approved'])->exists()) {
                throw ValidationException::withMessages(['status' => 'It has running bills. Cancel them first, or complete the work order.']);
            }
            foreach ($wo->bills()->with('vendorBill')->get() as $link) {
                $bill = $link->vendorBill;
                if ($bill->status !== 'cancelled') {
                    if ($bill->payments()->whereIn('status', ['approved', 'pending'])->exists()) {
                        throw ValidationException::withMessages(['status' => 'The advance was already paid. It cannot be cancelled.']);
                    }
                    $this->bills->cancel($bill, "Work order {$wo->wo_no} cancelled");
                }
            }
            $wo->update(['status' => 'cancelled']);

            return $wo->refresh();
        });
    }

    /** The contractor has finished. What was not billed is not owed. */
    public function complete(WorkOrder $wo): WorkOrder
    {
        return DB::transaction(function () use ($wo) {
            $wo = WorkOrder::query()->lockForUpdate()->findOrFail($wo->id);
            if ($wo->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only a running work order can be completed.']);
            }
            if ($wo->raBills()->whereIn('status', RaBill::OPEN)->exists()) {
                throw ValidationException::withMessages(['status' => 'A bill is still waiting. Finish it first.']);
            }
            $wo->update(['status' => 'completed', 'completed_at' => now()]);

            return $wo->refresh();
        });
    }

    /** Pay back the retention that was held (all of it, or a part). */
    public function releaseRetention(WorkOrder $wo, ?float $amount, User $by): WorkOrder
    {
        return DB::transaction(function () use ($wo, $amount, $by) {
            $wo = WorkOrder::query()->lockForUpdate()->findOrFail($wo->id);
            if ($wo->status !== 'completed') {
                throw ValidationException::withMessages(['status' => 'Retention is released after the work is completed.']);
            }
            $held = $this->retentionHeld($wo);
            $amount = round($amount ?? $held, 2);
            if ($amount <= 0 || $amount > $held + 0.004) {
                throw ValidationException::withMessages(['amount' => 'Only '.number_format($held, 2, '.', '').' is held.']);
            }
            $this->makeBill($wo, 'retention', $amount, "Retention release {$wo->wo_no}", $by, today());
            $wo->update(['retention_released' => round((float) $wo->retention_released + $amount, 2)]);

            return $wo->refresh();
        });
    }

    private function makeBill(WorkOrder $wo, string $kind, float $amount, string $description, User $by, $date, ?RaBill $ra = null, ?string $billNo = null): ?VendorBill
    {
        if ($amount <= 0) {
            return null;
        }
        $bill = $this->bills->create([
            'vendor_id' => $wo->vendor_id, 'building_id' => $wo->project->building_id, 'bill_no' => $billNo,
            'bill_date' => Carbon::parse($date)->toDateString(), 'amount' => $amount, 'description' => $description,
        ], $by);
        WoBill::create(['work_order_id' => $wo->id, 'vendor_bill_id' => $bill->id, 'kind' => $kind, 'ra_bill_id' => $ra?->id]);

        return $bill;
    }

    public function advanceAmount(WorkOrder $wo): float
    {
        return round((float) $wo->total * (float) $wo->advance_percent / 100, 2);
    }

    // ───────────────────────── measurement book ─────────────────────────

    /** @param  array<string, mixed>  $data  wo_item_id, date, floor?, qty, note? */
    public function record(WorkOrder $wo, array $data, User $user, ?UploadedFile $photo = null): Measurement
    {
        if (! $wo->isRunning()) {
            throw ValidationException::withMessages(['status' => 'Work can only be measured on an approved work order.']);
        }
        $item = WoItem::query()->where('work_order_id', $wo->id)->find((int) ($data['wo_item_id'] ?? 0));
        if (! $item) {
            throw ValidationException::withMessages(['wo_item_id' => 'Choose an item of this work order.']);
        }
        $qty = round((float) ($data['qty'] ?? 0), 3);
        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Quantity must be more than zero.']);
        }

        return Measurement::create([
            'work_order_id' => $wo->id, 'wo_item_id' => $item->id, 'date' => Carbon::parse($data['date'])->toDateString(),
            'floor' => $data['floor'] ?? null, 'qty' => $qty, 'note' => $data['note'] ?? null,
            'photo_path' => $photo?->store('measurements', 'local'), 'status' => 'recorded', 'measured_by' => $user->id,
        ]);
    }

    public function certify(Measurement $measurement, bool $approve, ?string $note, User $by): Measurement
    {
        return DB::transaction(function () use ($measurement, $approve, $note, $by) {
            $m = Measurement::query()->lockForUpdate()->findOrFail($measurement->id);
            if ($m->status !== 'recorded') {
                throw ValidationException::withMessages(['status' => 'This measurement was already decided.']);
            }
            if (! $approve && ! trim((string) $note)) {
                throw ValidationException::withMessages(['note' => 'Tell why it is rejected.']);
            }
            if ($approve) {
                $item = WoItem::findOrFail($m->wo_item_id);
                $done = (float) Measurement::query()->where('wo_item_id', $item->id)->where('status', 'certified')->sum('qty');
                if ($done + (float) $m->qty > (float) $item->qty + 0.0005) {
                    throw ValidationException::withMessages(['qty' => 'Together with the certified work this is more than the order ('.(float) $item->qty.' '.$item->unit.').']);
                }
            }
            $m->update([
                'status' => $approve ? 'certified' : 'rejected', 'certified_by' => $by->id, 'certified_at' => now(), 'certify_note' => $note,
            ]);

            return $m->refresh();
        });
    }

    public function deleteMeasurement(Measurement $m): void
    {
        if ($m->status === 'certified') {
            throw ValidationException::withMessages(['status' => 'A certified measurement cannot be deleted.']);
        }
        $m->delete();
    }

    // ───────────────────────── RA bill ─────────────────────────

    /** Take all certified, not yet billed measurements into a new bill. */
    public function createBill(WorkOrder $wo, User $user, ?string $date = null): RaBill
    {
        return DB::transaction(function () use ($wo, $user, $date) {
            $wo = WorkOrder::query()->lockForUpdate()->with('project')->findOrFail($wo->id);
            if (! $wo->isRunning()) {
                throw ValidationException::withMessages(['status' => 'Bills are made on an approved work order.']);
            }
            if ($wo->raBills()->whereIn('status', RaBill::OPEN)->exists()) {
                throw ValidationException::withMessages(['status' => 'A bill is already open. Finish or cancel it first.']);
            }

            $fresh = Measurement::query()->where('work_order_id', $wo->id)->where('status', 'certified')->whereNull('ra_bill_id')->get();
            if ($fresh->isEmpty()) {
                throw ValidationException::withMessages(['status' => 'There is no certified work that is not billed yet.']);
            }

            $billed = Measurement::query()->where('work_order_id', $wo->id)->where('status', 'certified')
                ->whereIn('ra_bill_id', RaBill::query()->where('work_order_id', $wo->id)->where('status', 'approved')->select('id'))
                ->selectRaw('wo_item_id, sum(qty) q')->groupBy('wo_item_id')->pluck('q', 'wo_item_id');

            $seq = (int) $wo->raBills()->max('seq') + 1;
            $bill = RaBill::create([
                'bill_no' => $this->numbers->next('ra_bill', now()), 'work_order_id' => $wo->id, 'seq' => $seq,
                'bill_date' => Carbon::parse($date ?? now())->toDateString(), 'status' => 'draft', 'created_by' => $user->id,
            ]);

            $items = WoItem::query()->where('work_order_id', $wo->id)->get()->keyBy('id');
            $freshByItem = $fresh->groupBy('wo_item_id')->map(fn ($g) => round((float) $g->sum('qty'), 3));
            $previousGross = 0.0;
            $gross = 0.0;
            foreach ($items as $id => $item) {
                $prev = round((float) ($billed[$id] ?? 0), 3);
                $this_ = (float) ($freshByItem[$id] ?? 0);
                $previousGross += round($prev * (float) $item->rate, 2);
                if ($this_ <= 0) {
                    continue;
                }
                $amount = round($this_ * (float) $item->rate, 2);
                $gross += $amount;
                $bill->lines()->create(['wo_item_id' => $id, 'cum_qty' => round($prev + $this_, 3), 'prev_qty' => $prev, 'this_qty' => $this_, 'rate' => $item->rate, 'amount' => $amount]);
            }
            Measurement::query()->whereIn('id', $fresh->pluck('id'))->update(['ra_bill_id' => $bill->id]);

            $bill->update(['previous_gross' => round($previousGross, 2), 'gross_this' => round($gross, 2), 'gross_to_date' => round($previousGross + $gross, 2)]);
            $this->deduct($bill->refresh(), $wo, []);

            return $bill->refresh();
        });
    }

    /** @param  array<string, mixed>  $data  bill_date?, material_deduction?, other_deduction?, other_note?, notes? */
    public function updateBill(RaBill $bill, array $data): RaBill
    {
        return DB::transaction(function () use ($bill, $data) {
            $bill = RaBill::query()->lockForUpdate()->findOrFail($bill->id);
            if ($bill->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only a draft bill can be changed.']);
            }
            $bill->update([
                'bill_date' => isset($data['bill_date']) ? Carbon::parse($data['bill_date'])->toDateString() : $bill->bill_date,
                'other_note' => $data['other_note'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);
            $this->deduct($bill->refresh(), $bill->workOrder()->with('project')->first(), $data);

            return $bill->refresh();
        });
    }

    /** Work out advance, retention, tax and material deductions and the net. */
    private function deduct(RaBill $bill, WorkOrder $wo, array $manual): void
    {
        $gross = (float) $bill->gross_this;
        $adv = (float) $wo->advance_percent > 0 ? min(round($gross * (float) $wo->advance_percent / 100, 2), $this->advanceOutstanding($wo, $bill->id)) : 0.0;
        $ret = round($gross * (float) $wo->retention_percent / 100, 2);
        $tax = round($gross * (float) $wo->tax_percent / 100, 2);
        $avail = $this->materialAvailable($wo, $bill->id);

        $other = round(max(0, (float) ($manual['other_deduction'] ?? $bill->other_deduction)), 2);
        if (isset($manual['material_deduction']) && $manual['material_deduction'] !== '' && $manual['material_deduction'] !== null) {
            $mat = round((float) $manual['material_deduction'], 2);
            if ($mat < 0 || $mat > $avail + 0.004) {
                throw ValidationException::withMessages(['material_deduction' => 'Only '.number_format($avail, 2, '.', '').' of material is still to be taken off.']);
            }
        } else {
            $mat = round(min($avail, max(0, $gross - $adv - $ret - $tax - $other)), 2);
        }

        $net = round($gross - $adv - $ret - $tax - $mat - $other, 2);
        if ($net < 0) {
            throw ValidationException::withMessages(['other_deduction' => 'The deductions are more than the bill.']);
        }

        $bill->update([
            'advance_recovery' => $adv, 'retention' => $ret, 'tax' => $tax, 'material_deduction' => $mat, 'other_deduction' => $other, 'net' => $net,
        ]);
    }

    public function submitBill(RaBill $bill, User $user): RaBill
    {
        return DB::transaction(function () use ($bill, $user) {
            $bill = RaBill::query()->lockForUpdate()->with('workOrder.project')->findOrFail($bill->id);
            if ($bill->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'This bill was already sent.']);
            }
            $bill->update(['status' => 'submitted']);
            $wo = $bill->workOrder;
            $this->tellManager($wo->project, $user, new Alert('cons_rabill', 'warn',
                ['building' => $wo->project->name, 'no' => $bill->bill_no],
                "/construction/projects/{$wo->project_id}/workorders/{$wo->id}/bills/{$bill->id}", "cons_ra:{$bill->id}", $wo->project->building_id));

            return $bill->refresh();
        });
    }

    public function decideBill(RaBill $bill, bool $approve, ?string $note, User $by): RaBill
    {
        return DB::transaction(function () use ($bill, $approve, $note, $by) {
            $bill = RaBill::query()->lockForUpdate()->findOrFail($bill->id);
            $wo = WorkOrder::query()->lockForUpdate()->with('project')->findOrFail($bill->work_order_id);
            if ($bill->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only a bill that was sent can be decided.']);
            }
            if (! $approve && ! trim((string) $note)) {
                throw ValidationException::withMessages(['note' => 'Tell why it is rejected.']);
            }

            if (! $approve) {
                $this->release($bill);
                $bill->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

                return $bill->refresh();
            }

            $vendorBill = $this->makeBill($wo, 'ra', (float) $bill->net, "{$bill->bill_no} / {$wo->wo_no} (RA {$bill->seq})", $by, $bill->bill_date, $bill, $bill->bill_no);
            $bill->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'vendor_bill_id' => $vendorBill?->id]);

            return $bill->refresh();
        });
    }

    public function cancelBill(RaBill $bill): RaBill
    {
        return DB::transaction(function () use ($bill) {
            $bill = RaBill::query()->lockForUpdate()->findOrFail($bill->id);
            if (! $bill->isOpen()) {
                throw ValidationException::withMessages(['status' => 'Only a bill that is not approved yet can be cancelled.']);
            }
            $this->release($bill);
            $bill->update(['status' => 'cancelled']);

            return $bill->refresh();
        });
    }

    private function release(RaBill $bill): void
    {
        Measurement::query()->where('ra_bill_id', $bill->id)->update(['ra_bill_id' => null]);
    }

    // ───────────────────────── numbers ─────────────────────────

    /** Advance given and not yet taken back (bills still being made count as taking it back). */
    public function advanceOutstanding(WorkOrder $wo, ?int $exceptBillId = null): float
    {
        $given = $this->advanceAmount($wo);
        $back = (float) RaBill::query()->where('work_order_id', $wo->id)->whereIn('status', ['draft', 'submitted', 'approved'])
            ->when($exceptBillId, fn ($q) => $q->where('id', '!=', $exceptBillId))->sum('advance_recovery');

        return max(0, round($given - $back, 2));
    }

    /** Value of material issued to this contractor. */
    public function materialIssued(WorkOrder $wo): float
    {
        return round((float) DB::table('cons_issue_lines as l')->join('cons_material_issues as i', 'i.id', '=', 'l.issue_id')
            ->where('i.work_order_id', $wo->id)->selectRaw('coalesce(sum(l.qty * l.unit_cost), 0) as v')->value('v'), 2);
    }

    /** Material given and not yet taken off a bill. */
    public function materialAvailable(WorkOrder $wo, ?int $exceptBillId = null): float
    {
        $taken = (float) RaBill::query()->where('work_order_id', $wo->id)->whereIn('status', ['draft', 'submitted', 'approved'])
            ->when($exceptBillId, fn ($q) => $q->where('id', '!=', $exceptBillId))->sum('material_deduction');

        return max(0, round($this->materialIssued($wo) - $taken, 2));
    }

    public function retentionHeld(WorkOrder $wo): float
    {
        $held = (float) RaBill::query()->where('work_order_id', $wo->id)->where('status', 'approved')->sum('retention');

        return max(0, round($held - (float) $wo->retention_released, 2));
    }

    /** Money paid out on the bills of the work order (approved payments). */
    public function paid(WorkOrder $wo): float
    {
        return round((float) Expense::query()->where('status', 'approved')
            ->whereIn('vendor_bill_id', WoBill::query()->where('work_order_id', $wo->id)->select('vendor_bill_id'))->sum('amount'), 2);
    }

    /** What is still owed on the bills made so far (approved payments only). */
    public function unpaid(WorkOrder $wo): float
    {
        $cents = 0;
        foreach (VendorBill::query()->whereIn('id', WoBill::query()->where('work_order_id', $wo->id)->select('vendor_bill_id'))->get() as $bill) {
            $cents += max(0, $bill->balanceCents());
        }

        return round($cents / 100, 2);
    }

    /**
     * Promised but not paid: what the order is worth (or what was billed, once it is completed)
     * less what we took off (material, tax, other) and what was paid.
     */
    public function committed(WorkOrder $wo): float
    {
        if (! in_array($wo->status, ['approved', 'completed'], true)) {
            return 0.0;
        }
        $approved = RaBill::query()->where('work_order_id', $wo->id)->where('status', 'approved');
        $expected = $wo->status === 'completed' ? (float) (clone $approved)->sum('gross_this') : (float) $wo->total;
        $deductions = (float) (clone $approved)->sum(DB::raw('material_deduction + tax + other_deduction'));

        return max(0, round($expected - $deductions - $this->paid($wo), 2));
    }

    /** The cost head a work order belongs to in the budget. */
    public function costHead(WorkOrder $wo): string
    {
        return $wo->type === 'labour_only' ? 'labour' : 'contractor';
    }

    /** @return array<string, float> */
    public function summary(WorkOrder $wo): array
    {
        $approved = RaBill::query()->where('work_order_id', $wo->id)->where('status', 'approved');
        $certified = (float) DB::table('cons_measurements as m')->join('cons_wo_items as i', 'i.id', '=', 'm.wo_item_id')
            ->where('m.work_order_id', $wo->id)->where('m.status', 'certified')->selectRaw('coalesce(sum(m.qty * i.rate), 0) as v')->value('v');
        $billed = (float) (clone $approved)->sum('gross_this');

        return [
            'total' => (float) $wo->total, 'certified' => round($certified, 2), 'billed' => round($billed, 2),
            'percent' => (float) $wo->total > 0 ? round($certified / (float) $wo->total * 100, 1) : 0.0,
            'advance' => $this->advanceAmount($wo), 'advance_recovered' => round((float) (clone $approved)->sum('advance_recovery'), 2),
            'retention_held' => $this->retentionHeld($wo), 'retention_released' => (float) $wo->retention_released,
            'material_issued' => $this->materialIssued($wo), 'material_deducted' => round((float) (clone $approved)->sum('material_deduction'), 2),
            'tax' => round((float) (clone $approved)->sum('tax'), 2), 'other' => round((float) (clone $approved)->sum('other_deduction'), 2),
            'net_billed' => round((float) (clone $approved)->sum('net'), 2),
            'paid' => $this->paid($wo), 'unpaid' => $this->unpaid($wo), 'committed' => $this->committed($wo),
        ];
    }

    /** Per item: ordered, certified, billed quantity. @return list<array<string, mixed>> */
    public function progress(WorkOrder $wo): array
    {
        $cert = Measurement::query()->where('work_order_id', $wo->id)->where('status', 'certified')->selectRaw('wo_item_id, sum(qty) q')->groupBy('wo_item_id')->pluck('q', 'wo_item_id');
        $wait = Measurement::query()->where('work_order_id', $wo->id)->where('status', 'recorded')->selectRaw('wo_item_id, sum(qty) q')->groupBy('wo_item_id')->pluck('q', 'wo_item_id');
        $billed = Measurement::query()->where('work_order_id', $wo->id)->where('status', 'certified')
            ->whereIn('ra_bill_id', RaBill::query()->where('work_order_id', $wo->id)->where('status', 'approved')->select('id'))
            ->selectRaw('wo_item_id, sum(qty) q')->groupBy('wo_item_id')->pluck('q', 'wo_item_id');

        return $wo->items()->get()->map(fn (WoItem $i) => [
            'id' => $i->id, 'description' => $i->description, 'unit' => $i->unit, 'qty' => (float) $i->qty, 'rate' => (float) $i->rate, 'amount' => (float) $i->amount,
            'certified' => round((float) ($cert[$i->id] ?? 0), 3), 'waiting' => round((float) ($wait[$i->id] ?? 0), 3), 'billed' => round((float) ($billed[$i->id] ?? 0), 3),
            'boq_item_id' => $i->boq_item_id,
        ])->all();
    }

    private function tellManager(Project $project, User $by, Alert $alert): void
    {
        $manager = $project->project_manager_id ? User::query()->where('is_active', true)->find($project->project_manager_id) : null;
        if ($manager && $manager->id !== $by->id && ! $manager->notifications()->where('data', 'like', '%"key":"'.$alert->key.'"%')->exists()) {
            $manager->notify($alert);
        }
    }
}