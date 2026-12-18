<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Item;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\PurchaseOrderLine;
use Modules\Core\Models\StockDoc;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;

/**
 * Purchase requisition: draft -> multi-level approval -> approved -> material receive -> (stock) -> material issue.
 *
 * Receiving goes through StockService, so stock, average cost and the ledger stay in one place.
 */
class PurchaseOrderService
{
    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly ApprovalService $approvals,
        private readonly StockService $stock,
    ) {}

    /**
     * Create a draft, or replace the content of a draft / rejected order.
     *
     * @param  array{vendor_id?: int|null, store_id: int, order_date: string, expected_on?: ?string, terms?: ?string, notes?: ?string, lines: list<array{item_id: int, qty: float|int|string, unit_cost: float|int|string}>}  $data
     */
    public function save(array $data, User $user, ?PurchaseOrder $po = null): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $user, $po) {
            if ($po) {
                $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);
                if (! $po->isEditable()) {
                    throw ValidationException::withMessages(['status' => 'Only a draft or rejected order can be changed.']);
                }
            }

            $store = Store::query()->visibleTo($user)->whereKey((int) $data['store_id'])->first();
            if (! $store || ! $store->is_active) {
                throw ValidationException::withMessages(['store_id' => 'Choose an active store you have access to.']);
            }
            $vendorId = null;
            if (! empty($data['vendor_id'])) {
                $vendor = Vendor::find((int) $data['vendor_id']);
                if (! $vendor || ! $vendor->is_active) {
                    throw ValidationException::withMessages(['vendor_id' => 'Choose an active vendor.']);
                }
                $vendorId = $vendor->id;
            }
            if (empty($data['lines'])) {
                throw ValidationException::withMessages(['lines' => 'Add at least one item.']);
            }

            $lines = [];
            $total = 0.0;
            foreach (array_values($data['lines']) as $i => $line) {
                $item = Item::find((int) $line['item_id']);
                if (! $item || ! $item->is_active) {
                    throw ValidationException::withMessages(["lines.$i.item_id" => 'Choose an active item.']);
                }
                $qty = round((float) $line['qty'], 3);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(["lines.$i.qty" => 'Quantity must be more than zero.']);
                }
                $cost = round(max(0, (float) ($line['unit_cost'] ?? 0)), 4);
                $lines[] = ['item_id' => $item->id, 'qty' => $qty, 'unit_cost' => $cost];
                $total += round($qty * $cost, 2);
            }

            $fields = [
                'vendor_id' => $vendorId,
                'store_id' => $store->id,
                'order_date' => Carbon::parse($data['order_date'])->toDateString(),
                'expected_on' => ! empty($data['expected_on']) ? Carbon::parse($data['expected_on'])->toDateString() : null,
                'terms' => $data['terms'] ?? null,
                'notes' => $data['notes'] ?? null,
                'total' => round($total, 2),
            ];

            if ($po) {
                $po->update($fields + ['status' => 'draft']);
                $po->lines()->delete();
            } else {
                $po = PurchaseOrder::create($fields + [
                    'po_no' => $this->numbers->next('purchase_requisition', Carbon::parse($data['order_date'])),
                    'status' => 'draft',
                    'created_by' => $user->id,
                ]);
            }

            $po->lines()->createMany($lines);

            return $po->refresh();
        });
    }

    /** Ask for approval (Department → Admin → Management). Small amounts / management cover go straight through. */
    public function submit(PurchaseOrder $po, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user) {
            $po = PurchaseOrder::query()->lockForUpdate()->with(['store', 'vendor'])->findOrFail($po->id);

            if (! $po->isEditable()) {
                throw ValidationException::withMessages(['status' => 'This requisition was already sent.']);
            }
            if (! $po->lines()->exists() || (float) $po->total <= 0) {
                throw ValidationException::withMessages(['lines' => 'The requisition has no value yet. Add the prices first.']);
            }

            $title = $po->vendor?->name ? "{$po->po_no} - {$po->vendor->name}" : $po->po_no;
            $approval = $this->approvals->submit(
                $po, 'purchase_requisition', $title, (float) $po->total,
                $po->store->building_id, $user, (float) config('cpms.po_approval_limit', 20000),
            );

            $po->update([
                'status' => $approval->status === 'approved' ? 'approved' : 'pending',
                'approval_level' => $approval->status === 'approved' ? null : $approval->level,
            ]);

            return $po->refresh();
        });
    }

    /** Called when the final approval step is decided (or the chain is rejected). */
    public function onDecided(Approval $approval): void
    {
        if (! in_array($approval->type, ['purchase_requisition', 'purchase_order'], true)) {
            return;
        }

        DB::transaction(function () use ($approval) {
            $po = PurchaseOrder::query()->lockForUpdate()->find($approval->subject_id);

            if ($po && $po->status === 'pending') {
                $po->update([
                    'status' => $approval->status === 'approved' ? 'approved' : 'rejected',
                    'approval_level' => null,
                ]);
            }
        });
    }

    /** Final-chain unapprove: put the requisition back to waiting. */
    public function onUnapproved(Approval $approval): void
    {
        if (! in_array($approval->type, ['purchase_requisition', 'purchase_order'], true)) {
            return;
        }

        DB::transaction(function () use ($approval) {
            $po = PurchaseOrder::query()->lockForUpdate()->find($approval->subject_id);
            if (! $po || ! in_array($po->status, ['approved', 'pending'], true)) {
                return;
            }
            // Only rewind while nothing has been received yet.
            if (in_array($po->status, ['partial', 'received'], true)) {
                return;
            }
            $po->update([
                'status' => 'pending',
                'approval_level' => $approval->level,
            ]);
        });
    }

    /**
     * Book a delivery against the order.
     *
     * @param  array{date: string, reference?: ?string, notes?: ?string, lines: list<array{line_id: int, qty: float|int|string, unit_cost?: float|int|string|null}>}  $data
     */
    public function receive(PurchaseOrder $po, array $data, User $user): StockDoc
    {
        return DB::transaction(function () use ($po, $data, $user) {
            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);

            if (! in_array($po->status, PurchaseOrder::RECEIVABLE, true)) {
                throw ValidationException::withMessages(['status' => 'Goods can only be received against an approved order.']);
            }

            $stockLines = [];
            $touched = [];
            foreach (array_values($data['lines']) as $i => $row) {
                $qty = round((float) ($row['qty'] ?? 0), 3);
                if ($qty <= 0) {
                    continue;   // nothing came for this line
                }

                $line = PurchaseOrderLine::query()->lockForUpdate()->where('purchase_order_id', $po->id)->find((int) $row['line_id']);
                if (! $line) {
                    throw ValidationException::withMessages(["lines.$i.line_id" => 'This line is not part of the order.']);
                }
                if ($qty > $line->remaining() + 0.0005) {
                    throw ValidationException::withMessages(["lines.$i.qty" => 'Only '.$line->remaining().' still to come for this line.']);
                }

                $stockLines[] = ['item_id' => $line->item_id, 'qty' => $qty, 'unit_cost' => isset($row['unit_cost']) && $row['unit_cost'] !== '' ? (float) $row['unit_cost'] : (float) $line->unit_cost];
                $touched[] = [$line, $qty];
            }

            if ($stockLines === []) {
                throw ValidationException::withMessages(['lines' => 'Enter the quantity that arrived.']);
            }

            $doc = $this->stock->receive([
                'store_id' => $po->store_id,
                'date' => $data['date'],
                'vendor_id' => $po->vendor_id,
                'purchase_order_id' => $po->id,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'lines' => $stockLines,
            ], $user);

            foreach ($touched as [$line, $qty]) {
                $line->update(['received_qty' => round((float) $line->received_qty + $qty, 3)]);
            }

            $complete = ! $po->lines()->get()->contains(fn (PurchaseOrderLine $l) => $l->remaining() > 0);
            $po->update(['status' => $complete ? 'received' : 'partial']);

            return $doc;
        });
    }

    /** Withdraw an order that has not been received from. */
    public function cancel(PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($po) {
            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);

            if (! in_array($po->status, ['draft', 'pending', 'rejected', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'Goods were already received. Close the order instead.']);
            }

            $this->approvals->cancelFor($po);
            $po->update(['status' => 'cancelled']);

            return $po->refresh();
        });
    }

    /** The rest of a part-delivered order will not come. */
    public function close(PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($po) {
            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);

            if ($po->status !== 'partial') {
                throw ValidationException::withMessages(['status' => 'Only a part-delivered order can be closed.']);
            }

            $po->update(['status' => 'closed']);

            return $po->refresh();
        });
    }

    /** A draft that was never sent can simply be thrown away. */
    public function delete(PurchaseOrder $po): void
    {
        DB::transaction(function () use ($po) {
            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);

            if ($po->status !== 'draft' || $po->approvals()->exists()) {
                throw ValidationException::withMessages(['status' => 'Only a draft that was never sent can be deleted. Cancel the order instead.']);
            }

            $po->delete();
        });
    }
}
