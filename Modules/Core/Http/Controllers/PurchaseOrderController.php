<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Item;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\PurchaseOrderLine;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Services\PurchaseOrderService;
use Modules\Core\Support\InventoryAbility;

/** Purchase requisitions: request → multi-level approval → material receive. */
class PurchaseOrderController
{
    public function __construct(
        private readonly PurchaseOrderService $orders,
        private readonly ApprovalService $approvals,
    ) {}

    private function authorizeView(Request $request, ?PurchaseOrder $po = null): void
    {
        abort_unless($request->user()->canAny([
            'core.inventory.manage', 'core.inventory.receive', 'core.inventory.issue', 'core.inventory.count',
            'core.purchasing.manage', 'core.approvals.decide',
            'core.requisitions.dept', 'core.requisitions.admin', 'core.requisitions.mgmt',
        ]), 403);

        if ($po) {
            abort_unless(PurchaseOrder::query()->visibleTo($request->user())->whereKey($po->id)->exists(), 403);
        }
    }

    private function authorizeOrder(Request $request, PurchaseOrder $po): void
    {
        abort_unless(PurchaseOrder::query()->visibleTo($request->user())->whereKey($po->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeView($request);

        $orders = PurchaseOrder::query()->visibleTo($request->user())->with(['vendor:id,name', 'store:id,name', 'creator:id,name'])
            ->when($request->string('status')->toString(), function ($q, $s) {
                return $s === 'open' ? $q->whereIn('status', ['draft', 'pending', 'approved', 'partial', 'rejected']) : $q->where('status', $s);
            })
            ->when($request->integer('vendor_id'), fn ($q, $id) => $q->where('vendor_id', $id))
            ->when($request->integer('store_id'), fn ($q, $id) => $q->where('store_id', $id))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where('po_no', 'like', "%{$s}%"))
            ->orderByDesc('order_date')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (PurchaseOrder $p) => [
                'id' => $p->id,
                'po_no' => $p->po_no,
                'status' => $p->status,
                'order_date' => $p->order_date->toDateString(),
                'expected_on' => $p->expected_on?->toDateString(),
                'vendor' => $p->vendor?->name,
                'store' => $p->store?->name,
                'total' => (float) $p->total,
                'by' => $p->creator?->name,
            ]);

        return Inertia::render('Core/Purchasing/Index', [
            'orders' => $orders,
            'statuses' => PurchaseOrder::STATUSES,
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
            'stores' => Store::query()->visibleTo($request->user())->orderBy('name')->get(['core_stores.id', 'name']),
            'filters' => $request->only('status', 'vendor_id', 'store_id', 'search'),
            'can' => ['create' => $request->user()->can('core.purchasing.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Purchasing/Form', ['order' => null] + $this->formOptions($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $po = $this->orders->save($this->validated($request), $request->user());

        return redirect()->route('core.purchasing.show', $po)->with('success', "{$po->po_no} saved as a draft requisition.");
    }

    public function edit(Request $request, PurchaseOrder $po): Response|RedirectResponse
    {
        $this->authorizeOrder($request, $po);

        if (! $po->isEditable()) {
            return redirect()->route('core.purchasing.show', $po)->with('error', 'Only a draft or rejected order can be changed.');
        }

        return Inertia::render('Core/Purchasing/Form', [
            'order' => [
                'id' => $po->id,
                'po_no' => $po->po_no,
                'vendor_id' => $po->vendor_id,
                'store_id' => $po->store_id,
                'order_date' => $po->order_date->toDateString(),
                'expected_on' => $po->expected_on?->toDateString(),
                'terms' => $po->terms,
                'notes' => $po->notes,
                'lines' => $po->lines()->get()->map(fn (PurchaseOrderLine $l) => ['item_id' => $l->item_id, 'qty' => (float) $l->qty, 'unit_cost' => (float) $l->unit_cost]),
            ],
        ] + $this->formOptions($request));
    }

    public function update(Request $request, PurchaseOrder $po): RedirectResponse
    {
        $this->authorizeOrder($request, $po);
        $this->orders->save($this->validated($request), $request->user(), $po);

        return redirect()->route('core.purchasing.show', $po)->with('success', 'Order updated.');
    }

    public function show(Request $request, PurchaseOrder $po): Response
    {
        $this->authorizeView($request, $po);
        $po->load(['vendor:id,name,phone', 'store:id,name', 'creator:id,name', 'lines.item:id,code,name,unit', 'receipts:id,doc_no,date,total_value,purchase_order_id']);

        $chain = $po->approvals()->with(['requester:id,name', 'decider:id,name'])->orderBy('id')->get();
        $approval = $chain->last();
        $user = $request->user();
        $levels = $this->approvals->levelsFor('purchase_requisition');

        return Inertia::render('Core/Purchasing/Show', [
            'order' => [
                'id' => $po->id,
                'po_no' => $po->po_no,
                'status' => $po->status,
                'approval_level' => $po->approval_level,
                'order_date' => $po->order_date->toDateString(),
                'expected_on' => $po->expected_on?->toDateString(),
                'vendor' => $po->vendor?->name,
                'vendor_phone' => $po->vendor?->phone,
                'store' => $po->store?->name,
                'terms' => $po->terms,
                'notes' => $po->notes,
                'total' => (float) $po->total,
                'by' => $po->creator?->name,
                'lines' => $po->lines->map(fn (PurchaseOrderLine $l) => [
                    'id' => $l->id,
                    'item' => $l->item?->name,
                    'code' => $l->item?->code,
                    'unit' => $l->item?->unit,
                    'qty' => (float) $l->qty,
                    'unit_cost' => (float) $l->unit_cost,
                    'received' => (float) $l->received_qty,
                    'remaining' => $l->remaining(),
                    'value' => round((float) $l->qty * (float) $l->unit_cost, 2),
                ]),
                'receipts' => $po->receipts->map(fn ($d) => ['id' => $d->id, 'doc_no' => $d->doc_no, 'date' => $d->date->toDateString(), 'total' => (float) $d->total_value]),
            ],
            'approval' => $approval ? [
                'status' => $approval->status,
                'level' => $approval->level,
                'step' => (int) $approval->step,
                'auto' => $approval->auto,
                'requester' => $approval->requester?->name,
                'decider' => $approval->decider?->name,
                'decided_at' => $approval->decided_at?->format('Y-m-d H:i'),
                'note' => $approval->note,
            ] : null,
            'approval_chain' => $chain->map(fn ($a) => [
                'id' => $a->id,
                'level' => $a->level,
                'step' => (int) $a->step,
                'status' => $a->status,
                'auto' => (bool) $a->auto,
                'decider' => $a->decider?->name,
                'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
                'note' => $a->note,
            ])->values(),
            'approval_levels' => collect($levels)->pluck('key')->values(),
            'approval_signatures' => in_array($po->status, ['approved', 'partial', 'received', 'closed'], true)
                ? $this->approvals->signaturesFor($po)
                : [],
            'can' => [
                'edit' => $po->isEditable() && ($user->can('core.purchasing.manage') || $user->can('core.purchasing.edit')),
                'submit' => $po->isEditable() && ($user->can('core.purchasing.manage') || $user->can('core.purchasing.submit')),
                'cancel' => in_array($po->status, ['draft', 'pending', 'rejected', 'approved'], true) && ($user->can('core.purchasing.manage') || $user->can('core.purchasing.cancel')),
                'delete' => $po->status === 'draft' && $chain->isEmpty() && ($user->can('core.purchasing.manage') || $user->can('core.purchasing.delete')),
                'receive' => in_array($po->status, PurchaseOrder::RECEIVABLE, true) && InventoryAbility::canReceive($user),
                'close' => $po->status === 'partial' && InventoryAbility::canReceive($user),
            ],
            'today' => today()->toDateString(),
        ]);
    }

    public function submit(Request $request, PurchaseOrder $po): RedirectResponse
    {
        $this->authorizeOrder($request, $po);
        $po = $this->orders->submit($po, $request->user());

        return back()->with('success', $po->status === 'approved'
            ? 'Requisition approved. Receive materials next.'
            : 'Sent for approval (Department → Admin → Management).');
    }

    public function cancel(Request $request, PurchaseOrder $po): RedirectResponse
    {
        $this->authorizeOrder($request, $po);
        $this->orders->cancel($po);

        return back()->with('success', 'Order cancelled.');
    }

    public function close(Request $request, PurchaseOrder $po): RedirectResponse
    {
        abort_unless(InventoryAbility::canReceive($request->user()), 403);
        $this->authorizeOrder($request, $po);
        $this->orders->close($po);

        return back()->with('success', 'Order closed.');
    }

    public function destroy(Request $request, PurchaseOrder $po): RedirectResponse
    {
        $this->authorizeOrder($request, $po);
        $this->orders->delete($po);

        return redirect()->route('core.purchasing.index')->with('success', 'Draft deleted.');
    }

    public function receive(Request $request, PurchaseOrder $po): RedirectResponse
    {
        abort_unless(InventoryAbility::canReceive($request->user()), 403);
        $this->authorizeOrder($request, $po);

        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $doc = $this->orders->receive($po, $data, $request->user());

        return redirect()->route('core.purchasing.show', $po)->with('success', "{$doc->doc_no} received.");
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'stores' => Store::query()->visibleTo($request->user())->where('is_active', true)->with('building:id,name')->orderBy('name')->get()
                ->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name, 'building' => $s->building?->name]),
            'items' => Item::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'unit_cost'])
                ->map(fn (Item $i) => $i->only(['id', 'code', 'name', 'unit']) + ['unit_cost' => (float) $i->unit_cost]),
            'today' => today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'store_id' => ['required', 'integer', 'exists:core_stores,id'],
            'order_date' => ['required', 'date'],
            'expected_on' => ['nullable', 'date', 'after_or_equal:order_date'],
            'terms' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'exists:core_items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.001', 'max:99999999'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ]);
    }
}
