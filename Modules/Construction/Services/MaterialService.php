<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\BoqVersion;
use Modules\Construction\Models\Grn;
use Modules\Construction\Models\IssueLine;
use Modules\Construction\Models\MaterialIssue;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Quotation;
use Modules\Construction\Models\Requisition;
use Modules\Construction\Models\WorkOrder;
use Modules\Construction\Models\RequisitionLine;
use Modules\Core\Models\Item;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\Approval;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Services\NumberSeries;
use Modules\Core\Services\PurchaseOrderService;
use Modules\Core\Services\StockService;
use Modules\Core\Services\VendorBillService;

/**
 * Site material: requisition -> (quotations) -> purchase order -> delivery (GRN) -> issue to the work.
 *
 * Purchase orders, stock and bills are the Core ones, so approvals, stock value and payables work as everywhere else.
 * This class adds the project side: who asked, which phase / BOQ item, challan and photo of the delivery.
 */
class MaterialService
{
    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly PurchaseOrderService $orders,
        private readonly StockService $stock,
        private readonly VendorBillService $bills,
        private readonly ApprovalService $approvals,
    ) {}

    /** The stock room of the project's building (made when it is first needed). */
    public function siteStore(Project $project): Store
    {
        return Store::query()->where('building_id', $project->building_id)->where('is_active', true)->orderBy('id')->first()
            ?? Store::create(['name' => $project->name.' Store', 'building_id' => $project->building_id]);
    }

    // ───────────────────────── requisition ─────────────────────────

    /** @param  array<string, mixed>  $data  phase_id?, needed_by?, purpose?, lines: list<{item_id, qty, boq_item_id?, note?}> */
    public function saveRequisition(Project $project, array $data, User $user, ?Requisition $requisition = null): Requisition
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'This project is not running, so no new material can be asked for.']);
        }

        return DB::transaction(function () use ($project, $data, $user, $requisition) {
            if ($requisition) {
                $requisition = Requisition::query()->lockForUpdate()->findOrFail($requisition->id);
                if ($requisition->project_id !== $project->id) {
                    abort(404);
                }
                if (! $requisition->isEditable()) {
                    throw ValidationException::withMessages(['status' => 'Only a draft or rejected requisition can be changed.']);
                }
            }

            $phaseId = ! empty($data['phase_id']) ? (int) $data['phase_id'] : null;
            if ($phaseId && ! Phase::query()->where('project_id', $project->id)->whereKey($phaseId)->exists()) {
                throw ValidationException::withMessages(['phase_id' => 'Choose a phase of this project.']);
            }

            $lines = $this->cleanLines($project, $data['lines'] ?? []);
            $fields = [
                'phase_id' => $phaseId,
                'needed_by' => ! empty($data['needed_by']) ? Carbon::parse($data['needed_by'])->toDateString() : null,
                'purpose' => $data['purpose'] ?? null,
            ];

            if ($requisition) {
                $requisition->update($fields + ['status' => 'draft', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null]);
                $requisition->lines()->delete();
            } else {
                $requisition = Requisition::create($fields + [
                    'req_no' => $this->numbers->next('requisition', now()),
                    'project_id' => $project->id,
                    'status' => 'draft',
                    'requested_by' => $user->id,
                ]);
            }
            $requisition->lines()->createMany($lines);

            return $requisition->refresh();
        });
    }

    /** @return list<array<string, mixed>> */
    private function cleanLines(Project $project, array $raw): array
    {
        if ($raw === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one material.']);
        }

        $boqIds = BoqItem::query()->whereIn('version_id', BoqVersion::query()->where('project_id', $project->id)->select('id'))->pluck('id')->all();
        $seen = [];
        $out = [];
        foreach (array_values($raw) as $i => $line) {
            $item = Item::find((int) ($line['item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                throw ValidationException::withMessages(["lines.$i.item_id" => 'Choose an active item.']);
            }
            if (isset($seen[$item->id])) {
                throw ValidationException::withMessages(["lines.$i.item_id" => "{$item->name} is listed twice. Add the quantities together."]);
            }
            $seen[$item->id] = true;

            $qty = round((float) ($line['qty'] ?? 0), 3);
            if ($qty <= 0) {
                throw ValidationException::withMessages(["lines.$i.qty" => 'Quantity must be more than zero.']);
            }
            $boq = ! empty($line['boq_item_id']) ? (int) $line['boq_item_id'] : null;
            if ($boq && ! in_array($boq, $boqIds, true)) {
                throw ValidationException::withMessages(["lines.$i.boq_item_id" => 'Choose a BOQ item of this project.']);
            }
            $out[] = ['item_id' => $item->id, 'qty' => $qty, 'boq_item_id' => $boq, 'note' => $line['note'] ?? null];
        }

        return $out;
    }

    public function submit(Requisition $requisition, User $user): Requisition
    {
        return DB::transaction(function () use ($requisition, $user) {
            $requisition = Requisition::query()->lockForUpdate()->findOrFail($requisition->id);
            if (! $requisition->isEditable() || ! $requisition->lines()->exists()) {
                throw ValidationException::withMessages(['status' => 'Only a requisition with material in it, that was not sent yet, can be sent.']);
            }
            $requisition->update(['status' => 'submitted', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null]);

            $project = $requisition->project()->first();
            $approval = $this->approvals->submit(
                $requisition,
                'requisition',
                $requisition->req_no.($project ? ' — '.$project->name : ''),
                0,
                $project?->building_id,
                $user,
                0,
                'construction.projects.manage',
            );

            if ($approval->status === 'approved') {
                $requisition->update([
                    'status' => 'approved', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => null,
                ]);
            } else {
                $manager = $project?->project_manager_id
                    ? User::query()->where('is_active', true)->find($project->project_manager_id)
                    : null;
                if ($manager && $manager->id !== $user->id) {
                    $manager->notify(new Alert(
                        'cons_requisition',
                        'warn',
                        ['building' => $project->name, 'req' => $requisition->req_no],
                        "/construction/projects/{$project->id}/materials/requisitions/{$requisition->id}",
                        "cons_req:{$requisition->id}",
                        $project->building_id,
                    ));
                }
            }

            return $requisition->refresh();
        });
    }

    public function decide(Requisition $requisition, bool $approve, ?string $note, User $by): Requisition
    {
        return DB::transaction(function () use ($requisition, $approve, $note, $by) {
            $requisition = Requisition::query()->lockForUpdate()->findOrFail($requisition->id);
            if ($requisition->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only a requisition that was sent can be decided.']);
            }
            // Pending inbox steps must go through ApprovalService (self-approve + person chain).
            if (Approval::query()->where('subject_type', $requisition->getMorphClass())
                ->where('subject_id', $requisition->getKey())->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'This requisition is waiting in Approvals. Decide it there so the approval chain is kept.',
                ]);
            }
            if (! $approve && ! trim((string) $note)) {
                throw ValidationException::withMessages(['note' => 'Tell why it is rejected.']);
            }
            $requisition->update([
                'status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note,
            ]);
            $this->approvals->cancelFor($requisition);

            return $requisition->refresh();
        });
    }

    /** Approvals inbox decided a requisition. */
    public function onDecided(Approval $approval): void
    {
        if ($approval->type !== 'requisition') {
            return;
        }

        $requisition = Requisition::query()->find($approval->subject_id);
        if (! $requisition || $requisition->status !== 'submitted') {
            return;
        }

        $by = User::query()->find($approval->decided_by);
        if (! $by) {
            return;
        }

        $this->decide($requisition, $approval->status === 'approved', $approval->note, $by);
    }

    /** Final-chain unapprove: approved material requisition goes back to submitted. */
    public function onUnapproved(Approval $approval): void
    {
        if ($approval->type !== 'requisition') {
            return;
        }

        DB::transaction(function () use ($approval) {
            $requisition = Requisition::query()->lockForUpdate()->find($approval->subject_id);
            if (! $requisition || $requisition->status !== 'approved') {
                return;
            }
            $requisition->update([
                'status' => 'submitted',
                'decided_by' => null,
                'decided_at' => null,
                'decision_note' => $approval->note,
            ]);
        });
    }

    public function cancel(Requisition $requisition): Requisition
    {
        return DB::transaction(function () use ($requisition) {
            $requisition = Requisition::query()->lockForUpdate()->findOrFail($requisition->id);
            $live = $requisition->orders()->whereNotIn('core_purchase_orders.status', ['cancelled', 'rejected'])->exists();
            if (in_array($requisition->status, ['cancelled', 'closed'], true) || $live) {
                throw ValidationException::withMessages(['status' => 'This requisition has purchase orders or is already finished.']);
            }
            $requisition->update(['status' => 'cancelled']);
            $this->approvals->cancelFor($requisition);

            return $requisition->refresh();
        });
    }

    /** The rest of an approved requisition will not be bought. */
    public function close(Requisition $requisition): Requisition
    {
        if ($requisition->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'Only an approved requisition can be closed.']);
        }
        $requisition->update(['status' => 'closed']);

        return $requisition->refresh();
    }

    /**
     * How much of each requested item is on purchase orders (cancelled and rejected ones do not count;
     * a closed one counts only what really came).
     *
     * @return array<int, float> item_id => qty
     */
    public function orderedQty(Requisition $requisition): array
    {
        $out = [];
        foreach ($requisition->orders()->with('lines')->get() as $po) {
            if (in_array($po->status, ['cancelled', 'rejected'], true)) {
                continue;
            }
            foreach ($po->lines as $line) {
                $qty = $po->status === 'closed' ? (float) $line->received_qty : (float) $line->qty;
                $out[$line->item_id] = round(($out[$line->item_id] ?? 0) + $qty, 3);
            }
        }

        return $out;
    }

    /** none | partial | full, by how much of the requested quantity is on orders. */
    public function orderState(Requisition $requisition): string
    {
        $ordered = $this->orderedQty($requisition);
        if (array_sum($ordered) <= 0) {
            return 'none';
        }
        foreach ($requisition->lines as $line) {
            if (($ordered[$line->item_id] ?? 0) + 0.0005 < (float) $line->qty) {
                return 'partial';
            }
        }

        return 'full';
    }

    // ───────────────────────── quotations ─────────────────────────

    /** @param  array<string, mixed>  $data  vendor_id, quoted_on, valid_until?, delivery_days?, terms?, prices: list<{requisition_line_id, unit_price}> */
    public function addQuotation(Requisition $requisition, array $data, User $user): Quotation
    {
        if ($requisition->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'Quotations can be added to an approved requisition.']);
        }
        $vendor = Vendor::find((int) ($data['vendor_id'] ?? 0));
        if (! $vendor || ! $vendor->is_active) {
            throw ValidationException::withMessages(['vendor_id' => 'Choose an active vendor.']);
        }

        return DB::transaction(function () use ($requisition, $data, $user, $vendor) {
            $lineIds = $requisition->lines()->pluck('id')->all();
            $prices = [];
            foreach (array_values($data['prices'] ?? []) as $i => $row) {
                $id = (int) ($row['requisition_line_id'] ?? 0);
                if (! in_array($id, $lineIds, true)) {
                    throw ValidationException::withMessages(["prices.$i.requisition_line_id" => 'This line is not part of the requisition.']);
                }
                if (! isset($row['unit_price']) || $row['unit_price'] === '' || (float) $row['unit_price'] < 0) {
                    continue;                                       // not quoted for this line
                }
                $prices[$id] = round((float) $row['unit_price'], 4);
            }
            if ($prices === []) {
                throw ValidationException::withMessages(['prices' => 'Enter at least one price.']);
            }

            $quotation = Quotation::create([
                'requisition_id' => $requisition->id, 'vendor_id' => $vendor->id,
                'quoted_on' => Carbon::parse($data['quoted_on'] ?? now())->toDateString(),
                'valid_until' => ! empty($data['valid_until']) ? Carbon::parse($data['valid_until'])->toDateString() : null,
                'delivery_days' => $data['delivery_days'] ?? null, 'terms' => $data['terms'] ?? null,
                'created_by' => $user->id,
            ]);
            foreach ($prices as $lineId => $price) {
                $quotation->lines()->create(['requisition_line_id' => $lineId, 'unit_price' => $price]);
            }

            return $quotation->load('lines');
        });
    }

    /** The one we want to buy from (only one at a time). */
    public function selectQuotation(Quotation $quotation): Quotation
    {
        DB::transaction(function () use ($quotation) {
            Quotation::query()->where('requisition_id', $quotation->requisition_id)->update(['selected' => false]);
            $quotation->update(['selected' => true]);
        });

        return $quotation->refresh();
    }

    public function deleteQuotation(Quotation $quotation): void
    {
        if (DB::table('cons_requisition_orders')->where('quotation_id', $quotation->id)->exists()) {
            throw ValidationException::withMessages(['quotation' => 'A purchase order was made from this quotation.']);
        }
        $quotation->delete();
    }

    /** What the quotation would cost for the quantity still to buy: [total, lines priced, lines in requisition]. @return array{total: float, priced: int, lines: int} */
    public function quotationTotal(Requisition $requisition, Quotation $quotation, ?array $ordered = null): array
    {
        $ordered ??= [];
        $prices = $quotation->lines->pluck('unit_price', 'requisition_line_id');
        $total = 0.0;
        foreach ($requisition->lines as $line) {
            if ($prices->has($line->id)) {
                $total += max(0, (float) $line->qty - ($ordered[$line->item_id] ?? 0)) * (float) $prices[$line->id];
            }
        }

        return ['total' => round($total, 2), 'priced' => $prices->count(), 'lines' => $requisition->lines->count()];
    }

    /** Make the purchase order for what is still to buy at the quoted prices, and send it for approval. */
    public function createOrder(Requisition $requisition, Quotation $quotation, User $user, ?string $expectedOn = null): PurchaseOrder
    {
        if ($requisition->status !== 'approved' || $quotation->requisition_id !== $requisition->id) {
            throw ValidationException::withMessages(['status' => 'Orders can only be made from a quotation of an approved requisition.']);
        }

        return DB::transaction(function () use ($requisition, $quotation, $user, $expectedOn) {
            $requisition = Requisition::query()->lockForUpdate()->findOrFail($requisition->id);
            $requisition->load('lines', 'project');
            $quotation->load('lines');

            $ordered = $this->orderedQty($requisition);
            $prices = $quotation->lines->pluck('unit_price', 'requisition_line_id');
            $lines = [];
            foreach ($requisition->lines as $line) {
                $left = round((float) $line->qty - ($ordered[$line->item_id] ?? 0), 3);
                if ($left > 0 && $prices->has($line->id)) {
                    $lines[] = ['item_id' => $line->item_id, 'qty' => $left, 'unit_cost' => (float) $prices[$line->id]];
                }
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['quotation' => 'Nothing is left to order from this quotation.']);
            }

            $po = $this->orders->save([
                'vendor_id' => $quotation->vendor_id,
                'store_id' => $this->siteStore($requisition->project)->id,
                'order_date' => now()->toDateString(),
                'expected_on' => $expectedOn ?: ($requisition->needed_by?->toDateString()),
                'terms' => $quotation->terms,
                'notes' => "Requisition {$requisition->req_no} - {$requisition->project->name}",
                'lines' => $lines,
            ], $user);

            DB::table('cons_requisition_orders')->insert([
                'requisition_id' => $requisition->id, 'purchase_order_id' => $po->id, 'quotation_id' => $quotation->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->orders->submit($po, $user);
        });
    }

    // ───────────────────────── delivery (GRN) ─────────────────────────

    /** Does the order belong to this project (asked for by one of its requisitions, or delivered to its store)? */
    public function ownsOrder(Project $project, PurchaseOrder $po): bool
    {
        return DB::table('cons_requisition_orders as ro')->join('cons_requisitions as r', 'r.id', '=', 'ro.requisition_id')
            ->where('ro.purchase_order_id', $po->id)->where('r.project_id', $project->id)->exists()
            || Store::query()->whereKey($po->store_id)->where('building_id', $project->building_id)->exists();
    }

    /**
     * Book a delivery: stock in, GRN paperwork, and (unless told not to) the supplier's bill.
     *
     * @param  array<string, mixed>  $data  date, challan_no?, truck_no?, quality?, note?, create_bill?, due_date?, lines: list<{line_id, qty, unit_cost?}>
     */
    public function receive(Project $project, PurchaseOrder $po, array $data, User $user, ?UploadedFile $photo = null): Grn
    {
        if (! $this->ownsOrder($project, $po)) {
            abort(404);
        }
        $quality = $data['quality'] ?? 'ok';
        if ($quality === 'issue' && ! trim((string) ($data['note'] ?? ''))) {
            throw ValidationException::withMessages(['note' => 'Write what was short or damaged.']);
        }

        return DB::transaction(function () use ($project, $po, $data, $user, $photo, $quality) {
            $doc = $this->orders->receive($po, [
                'date' => $data['date'], 'reference' => $data['challan_no'] ?? null, 'notes' => $data['note'] ?? null, 'lines' => $data['lines'],
            ], $user);

            $billId = null;
            if (($data['create_bill'] ?? true) && (float) $doc->total_value > 0) {
                $billId = $this->bills->create([
                    'vendor_id' => $po->vendor_id, 'building_id' => $project->building_id,
                    'bill_no' => $data['challan_no'] ?? null, 'bill_date' => $data['date'], 'due_date' => $data['due_date'] ?? null,
                    'amount' => $doc->total_value, 'description' => "{$doc->doc_no} / {$po->po_no}",
                ], $user)->id;
            }

            return Grn::create([
                'stock_doc_id' => $doc->id, 'project_id' => $project->id, 'purchase_order_id' => $po->id,
                'challan_no' => $data['challan_no'] ?? null, 'truck_no' => $data['truck_no'] ?? null, 'quality' => $quality,
                'photo_path' => $photo?->store('grn', 'local'), 'note' => $data['note'] ?? null,
                'vendor_bill_id' => $billId, 'received_by' => $user->id,
            ]);
        });
    }

    // ───────────────────────── issue to the work ─────────────────────────

    /** @param  array<string, mixed>  $data  date, phase_id?, work_order_id?, floor?, issued_to?, note?, lines: list<{item_id, qty, boq_item_id?}> */
    public function issue(Project $project, array $data, User $user): MaterialIssue
    {
        if ($project->status === 'cancelled') {
            throw ValidationException::withMessages(['project' => 'This project was cancelled.']);
        }
        $phaseId = ! empty($data['phase_id']) ? (int) $data['phase_id'] : null;
        if ($phaseId && ! Phase::query()->where('project_id', $project->id)->whereKey($phaseId)->exists()) {
            throw ValidationException::withMessages(['phase_id' => 'Choose a phase of this project.']);
        }
        $clean = $this->cleanLines($project, $data['lines'] ?? []);
        $wo = ! empty($data['work_order_id']) ? WorkOrder::query()->where('project_id', $project->id)->where('status', 'approved')->with('vendor:id,name')->find((int) $data['work_order_id']) : null;
        if (! empty($data['work_order_id']) && ! $wo) {
            throw ValidationException::withMessages(['work_order_id' => 'Choose a work order of this project.']);
        }

        return DB::transaction(function () use ($project, $data, $user, $phaseId, $clean, $wo) {
            $phase = $phaseId ? Phase::find($phaseId) : null;
            $purpose = trim('Site issue'.($phase ? ' - '.$phase->name : '').(! empty($data['floor']) ? ' ('.$data['floor'].')' : ''));

            $doc = $this->stock->issue([
                'store_id' => $this->siteStore($project)->id, 'date' => $data['date'], 'building_id' => $project->building_id,
                'purpose' => $purpose, 'notes' => $data['note'] ?? null,
                'lines' => array_map(fn ($l) => ['item_id' => $l['item_id'], 'qty' => $l['qty']], $clean),
            ], $user);

            $issue = MaterialIssue::create([
                'stock_doc_id' => $doc->id, 'project_id' => $project->id, 'phase_id' => $phaseId, 'work_order_id' => $wo?->id,
                'floor' => $data['floor'] ?? null, 'issued_to' => ! empty($data['issued_to']) ? $data['issued_to'] : $wo?->vendor?->name, 'note' => $data['note'] ?? null, 'issued_by' => $user->id,
            ]);

            $costs = $doc->lines()->get()->keyBy('item_id');
            foreach ($clean as $l) {
                IssueLine::create([
                    'issue_id' => $issue->id, 'item_id' => $l['item_id'], 'boq_item_id' => $l['boq_item_id'],
                    'qty' => $l['qty'], 'unit_cost' => (float) ($costs->get($l['item_id'])?->unit_cost ?? 0),
                ]);
            }

            return $issue->refresh();
        });
    }

    // ───────────────────────── views ─────────────────────────

    /** What is in the site store now. @return list<array<string, mixed>> */
    public function stockOverview(Project $project): array
    {
        $store = Store::query()->where('building_id', $project->building_id)->where('is_active', true)->orderBy('id')->first();
        if (! $store) {
            return [];
        }

        return StockBalance::query()->where('store_id', $store->id)->with('item:id,code,name,unit,min_stock')->get()
            ->filter(fn ($b) => (float) $b->qty != 0 || (float) $b->item->min_stock > 0)
            ->map(fn ($b) => [
                'item_id' => $b->item_id, 'code' => $b->item->code, 'name' => $b->item->name, 'unit' => $b->item->unit,
                'qty' => (float) $b->qty, 'avg_cost' => (float) $b->avg_cost, 'value' => $b->value(),
                'min_stock' => (float) $b->item->min_stock, 'low' => (float) $b->item->min_stock > 0 && (float) $b->qty <= (float) $b->item->min_stock,
            ])->sortBy('name')->values()->all();
    }

    /** What was issued to each phase and BOQ item. @return array{phases: list<array<string, mixed>>, boq: list<array<string, mixed>>, total: float} */
    public function consumption(Project $project): array
    {
        $rows = IssueLine::query()
            ->join('cons_material_issues as i', 'i.id', '=', 'cons_issue_lines.issue_id')
            ->where('i.project_id', $project->id)
            ->selectRaw('i.phase_id, cons_issue_lines.boq_item_id, sum(cons_issue_lines.qty * cons_issue_lines.unit_cost) as value')
            ->groupBy('i.phase_id', 'cons_issue_lines.boq_item_id')->get();

        $phases = Phase::query()->where('project_id', $project->id)->pluck('name', 'id');
        $boq = BoqItem::query()->whereIn('id', $rows->pluck('boq_item_id')->filter())->get(['id', 'code', 'description', 'amount'])->keyBy('id');

        return [
            'phases' => $rows->groupBy('phase_id')->map(fn ($g, $id) => [
                'phase_id' => $id ?: null, 'name' => $phases[$id] ?? null, 'value' => round((float) $g->sum('value'), 2),
            ])->values()->all(),
            'boq' => $rows->whereNotNull('boq_item_id')->groupBy('boq_item_id')->map(fn ($g, $id) => [
                'boq_item_id' => $id, 'code' => $boq[$id]->code ?? null, 'description' => $boq[$id]->description ?? null,
                'amount' => (float) ($boq[$id]->amount ?? 0), 'value' => round((float) $g->sum('value'), 2),
            ])->values()->all(),
            'total' => round((float) $rows->sum('value'), 2),
        ];
    }

    private function notify(User $user, Alert $alert): void
    {
        if (! $user->notifications()->where('data', 'like', '%"key":"'.$alert->key.'"%')->exists()) {
            $user->notify($alert);
        }
    }
}