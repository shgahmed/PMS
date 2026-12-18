<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\BoqVersion;
use Modules\Construction\Models\Grn;
use Modules\Construction\Models\MaterialIssue;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Quotation;
use Modules\Construction\Models\Requisition;
use Modules\Construction\Services\MaterialService;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Item;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Services\ApprovalService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Site material of a project: requisitions, quotations, purchase orders, deliveries (GRN) and issues. */
class MaterialController extends Controller
{
    public function __construct(
        private readonly MaterialService $materials,
        private readonly ApprovalService $approvals,
    ) {}

    /** All projects with what is waiting. */
    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->limit(300)->get();
        $ids = $projects->pluck('id');

        $waiting = Requisition::query()->whereIn('project_id', $ids)->where('status', 'submitted')->selectRaw('project_id, count(*) c')->groupBy('project_id')->pluck('c', 'project_id');
        $toBuy = Requisition::query()->whereIn('project_id', $ids)->where('status', 'approved')->selectRaw('project_id, count(*) c')->groupBy('project_id')->pluck('c', 'project_id');
        $coming = DB::table('cons_requisition_orders as ro')->join('cons_requisitions as r', 'r.id', '=', 'ro.requisition_id')
            ->join('core_purchase_orders as po', 'po.id', '=', 'ro.purchase_order_id')
            ->whereIn('r.project_id', $ids)->whereIn('po.status', PurchaseOrder::RECEIVABLE)
            ->selectRaw('r.project_id, count(*) c')->groupBy('r.project_id')->pluck('c', 'r.project_id');

        return Inertia::render('Construction/Materials/Index', [
            'projects' => $projects->map(function (Project $p) use ($waiting, $toBuy, $coming) {
                $stock = collect($this->materials->stockOverview($p));

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'waiting' => (int) ($waiting[$p->id] ?? 0), 'to_buy' => (int) ($toBuy[$p->id] ?? 0), 'coming' => (int) ($coming[$p->id] ?? 0),
                    'stock_value' => round($stock->sum('value'), 2), 'low' => $stock->where('low', true)->count(),
                ];
            })->values(),
        ]);
    }

    /** One project: stock, requisitions, deliveries, issues. */
    public function hub(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $user = $request->user();

        $requisitions = Requisition::query()->where('project_id', $project->id)->with(['phase:id,name,name_bn', 'requester:id,name', 'lines', 'orders'])->orderByDesc('id')->limit(100)->get();

        $orders = PurchaseOrder::query()->whereIn('id', DB::table('cons_requisition_orders as ro')->join('cons_requisitions as r', 'r.id', '=', 'ro.requisition_id')
            ->where('r.project_id', $project->id)->select('ro.purchase_order_id'))
            ->orWhereIn('store_id', Store::query()->where('building_id', $project->building_id)->select('id'))
            ->with('vendor:id,name')->orderByDesc('id')->limit(100)->get();

        $grns = Grn::query()->where('project_id', $project->id)->with(['purchaseOrder:id,po_no,vendor_id', 'purchaseOrder.vendor:id,name', 'stockDoc:id,doc_no,date,total_value', 'receiver:id,name'])->orderByDesc('id')->limit(100)->get();
        $bills = VendorBill::query()->whereIn('id', $grns->pluck('vendor_bill_id')->filter())->withPaid()->get()->keyBy('id');

        $issues = MaterialIssue::query()->where('project_id', $project->id)->with(['phase:id,name,name_bn', 'issuer:id,name', 'stockDoc:id,doc_no,date', 'lines.item:id,name,unit'])->orderByDesc('id')->limit(100)->get();

        return Inertia::render('Construction/Materials/Hub', [
            'project' => $this->projectInfo($project),
            'tab' => in_array($request->query('tab'), ['requisitions', 'orders', 'receipts', 'issues', 'stock'], true) ? $request->query('tab') : 'requisitions',
            'stock' => $this->materials->stockOverview($project),
            'consumption' => $this->materials->consumption($project),
            'requisitions' => $requisitions->map(fn (Requisition $r) => [
                'id' => $r->id, 'req_no' => $r->req_no, 'status' => $r->status, 'order_state' => $r->status === 'approved' ? $this->materials->orderState($r) : null,
                'phase' => $r->phase?->name, 'phase_bn' => $r->phase?->name_bn, 'needed_by' => $r->needed_by?->toDateString(), 'purpose' => $r->purpose,
                'lines' => $r->lines->count(), 'by' => $r->requester?->name, 'at' => $r->created_at?->format('Y-m-d'),
            ])->values(),
            'orders' => $orders->map(fn (PurchaseOrder $po) => [
                'id' => $po->id, 'po_no' => $po->po_no, 'vendor' => $po->vendor?->name, 'status' => $po->status, 'total' => $po->total,
                'date' => $po->order_date?->toDateString(), 'expected_on' => $po->expected_on?->toDateString(), 'receivable' => in_array($po->status, PurchaseOrder::RECEIVABLE, true),
            ])->values(),
            'receipts' => $grns->map(fn (Grn $g) => [
                'id' => $g->id, 'doc_no' => $g->stockDoc?->doc_no, 'date' => $g->stockDoc?->date?->toDateString(), 'po_no' => $g->purchaseOrder?->po_no,
                'vendor' => $g->purchaseOrder?->vendor?->name, 'challan_no' => $g->challan_no, 'truck_no' => $g->truck_no, 'quality' => $g->quality, 'note' => $g->note,
                'value' => $g->stockDoc?->total_value, 'photo' => (bool) $g->photo_path, 'by' => $g->receiver?->name,
                'bill_state' => $g->vendor_bill_id ? ($bills->get($g->vendor_bill_id)?->paymentState()) : null,
            ])->values(),
            'issues' => $issues->map(fn (MaterialIssue $i) => [
                'id' => $i->id, 'doc_no' => $i->stockDoc?->doc_no, 'date' => $i->stockDoc?->date?->toDateString(), 'phase' => $i->phase?->name, 'phase_bn' => $i->phase?->name_bn,
                'floor' => $i->floor, 'issued_to' => $i->issued_to, 'note' => $i->note, 'by' => $i->issuer?->name,
                'lines' => $i->lines->map(fn ($l) => ['item' => $l->item?->name, 'unit' => $l->item?->unit, 'qty' => (float) $l->qty, 'value' => round((float) $l->qty * (float) $l->unit_cost, 2)])->values(),
            ])->values(),
            'can' => $this->can($request),
        ]);
    }

    // ───────────────────────── requisition ─────────────────────────

    public function createRequisition(Request $request, Project $project): Response
    {
        return $this->requisitionForm($request, $this->visible($request, $project), null);
    }

    public function editRequisition(Request $request, Project $project, Requisition $requisition): Response
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $requisition);
        abort_unless($requisition->isEditable(), 403);

        return $this->requisitionForm($request, $project, $requisition->load('lines'));
    }

    private function requisitionForm(Request $request, Project $project, ?Requisition $requisition): Response
    {
        $version = BoqVersion::query()->where('project_id', $project->id)->orderByDesc('version_no')->first();

        return Inertia::render('Construction/Materials/RequisitionForm', [
            'project' => $this->projectInfo($project),
            'requisition' => $requisition ? [
                'id' => $requisition->id, 'req_no' => $requisition->req_no, 'phase_id' => $requisition->phase_id, 'needed_by' => $requisition->needed_by?->toDateString(),
                'purpose' => $requisition->purpose, 'decision_note' => $requisition->status === 'rejected' ? $requisition->decision_note : null,
                'lines' => $requisition->lines->map(fn ($l) => ['item_id' => $l->item_id, 'qty' => (float) $l->qty, 'boq_item_id' => $l->boq_item_id, 'note' => $l->note])->values(),
            ] : null,
            'phases' => $project->phases()->get(['id', 'name', 'name_bn']),
            'items' => Item::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit']),
            'boqItems' => $version ? BoqItem::query()->where('version_id', $version->id)->where('cost_head', 'material')->orderBy('seq')->get(['id', 'code', 'description']) : [],
            'today' => today()->toDateString(),
        ]);
    }

    public function storeRequisition(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $r = $this->materials->saveRequisition($project, $this->validatedRequisition($request), $request->user());
        if ($request->boolean('send')) {
            $this->materials->submit($r, $request->user());
        }

        return redirect()->route('construction.projects.materials.requisitions.show', [$project, $r])->with('success', $request->boolean('send') ? 'Requisition sent for approval.' : 'Requisition saved.');
    }

    public function updateRequisition(Request $request, Project $project, Requisition $requisition): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $requisition);
        $r = $this->materials->saveRequisition($project, $this->validatedRequisition($request), $request->user(), $requisition);
        if ($request->boolean('send')) {
            $this->materials->submit($r, $request->user());
        }

        return redirect()->route('construction.projects.materials.requisitions.show', [$project, $r])->with('success', $request->boolean('send') ? 'Requisition sent for approval.' : 'Requisition saved.');
    }

    /** @return array<string, mixed> */
    private function validatedRequisition(Request $request): array
    {
        return $request->validate([
            'phase_id' => ['nullable', 'integer'],
            'needed_by' => ['nullable', 'date'],
            'purpose' => ['nullable', 'string', 'max:250'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'exists:core_items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.001', 'max:99999999'],
            'lines.*.boq_item_id' => ['nullable', 'integer'],
            'lines.*.note' => ['nullable', 'string', 'max:250'],
        ]);
    }

    public function showRequisition(Request $request, Project $project, Requisition $requisition): Response
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $requisition);
        $requisition->load(['phase:id,name,name_bn', 'requester:id,name', 'decider:id,name', 'lines.item:id,code,name,unit', 'lines.boqItem:id,code,description', 'quotations.vendor:id,name', 'quotations.lines', 'orders.vendor:id,name']);

        $ordered = $this->materials->orderedQty($requisition);
        $quotations = $requisition->quotations->map(function (Quotation $q) use ($requisition, $ordered) {
            $t = $this->materials->quotationTotal($requisition, $q, $ordered);

            return [
                'id' => $q->id, 'vendor' => $q->vendor?->name, 'vendor_id' => $q->vendor_id, 'quoted_on' => $q->quoted_on?->toDateString(), 'valid_until' => $q->valid_until?->toDateString(),
                'delivery_days' => $q->delivery_days, 'terms' => $q->terms, 'selected' => $q->selected, 'total' => $t['total'], 'priced' => $t['priced'], 'lines_count' => $t['lines'],
                'prices' => $q->lines->pluck('unit_price', 'requisition_line_id')->map(fn ($v) => (float) $v),
                'ordered' => DB::table('cons_requisition_orders')->where('quotation_id', $q->id)->exists(),
            ];
        })->values();

        // the cheapest total among the quotes that cover every line
        $complete = $quotations->filter(fn ($q) => $q['priced'] === $q['lines_count'] && $q['total'] > 0);
        $cheapest = $complete->isNotEmpty() ? $complete->sortBy('total')->first()['id'] : null;

        return Inertia::render('Construction/Materials/RequisitionShow', [
            'project' => $this->projectInfo($project),
            'requisition' => [
                'id' => $requisition->id, 'req_no' => $requisition->req_no, 'status' => $requisition->status, 'order_state' => $requisition->status === 'approved' ? $this->materials->orderState($requisition) : null,
                'phase' => $requisition->phase?->name, 'phase_bn' => $requisition->phase?->name_bn, 'needed_by' => $requisition->needed_by?->toDateString(), 'purpose' => $requisition->purpose,
                'by' => $requisition->requester?->name, 'decided_by' => $requisition->decider?->name, 'decided_at' => $requisition->decided_at?->format('Y-m-d H:i'), 'decision_note' => $requisition->decision_note,
                'editable' => $requisition->isEditable(), 'has_orders' => $requisition->orders->whereNotIn('status', ['cancelled', 'rejected'])->isNotEmpty(),
            ],
            'lines' => $requisition->lines->map(fn ($l) => [
                'id' => $l->id, 'item' => $l->item?->name, 'code' => $l->item?->code, 'unit' => $l->item?->unit, 'qty' => (float) $l->qty, 'note' => $l->note,
                'boq' => $l->boqItem ? trim(($l->boqItem->code ? $l->boqItem->code.' ' : '').$l->boqItem->description) : null,
                'ordered' => $ordered[$l->item_id] ?? 0.0,
            ])->values(),
            'quotations' => $quotations, 'cheapest' => $cheapest,
            'orders' => $requisition->orders->map(fn (PurchaseOrder $po) => [
                'id' => $po->id, 'po_no' => $po->po_no, 'vendor' => $po->vendor?->name, 'status' => $po->status, 'total' => $po->total, 'receivable' => in_array($po->status, PurchaseOrder::RECEIVABLE, true),
            ])->values(),
            'vendors' => Vendor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'today' => today()->toDateString(),
            'can' => $this->can($request),
        ]);
    }

    public function submitRequisition(Request $request, Project $project, Requisition $requisition): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        $this->materials->submit($requisition, $request->user());

        return back()->with('success', 'Requisition sent for approval.');
    }

    public function decideRequisition(Request $request, Project $project, Requisition $requisition): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:250']]);
        $approve = $data['decision'] === 'approve';
        $pending = Approval::query()
            ->where('subject_type', $requisition->getMorphClass())
            ->where('subject_id', $requisition->getKey())
            ->where('status', 'pending')
            ->orderBy('step')
            ->first();
        if ($pending) {
            $this->approvals->decide($pending, $approve, $request->user(), $data['note'] ?? null);
        } else {
            $this->materials->decide($requisition, $approve, $data['note'] ?? null, $request->user());
        }

        return back()->with('success', $approve ? 'Requisition approved.' : 'Requisition rejected.');
    }

    public function cancelRequisition(Request $request, Project $project, Requisition $requisition): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        $this->materials->cancel($requisition);

        return back()->with('success', 'Requisition cancelled.');
    }

    public function closeRequisition(Request $request, Project $project, Requisition $requisition): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        $this->materials->close($requisition);

        return back()->with('success', 'Requisition closed.');
    }

    // ───────────────────────── quotations and orders (purchasing) ─────────────────────────

    public function storeQuotation(Request $request, Project $project, Requisition $requisition): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        $data = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:core_vendors,id'],
            'quoted_on' => ['required', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:quoted_on'],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'terms' => ['nullable', 'string', 'max:250'],
            'prices' => ['required', 'array', 'min:1', 'max:200'],
            'prices.*.requisition_line_id' => ['required', 'integer'],
            'prices.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        $this->materials->addQuotation($requisition, $data, $request->user());

        return back()->with('success', 'Quotation added.');
    }

    public function selectQuotation(Request $request, Project $project, Requisition $requisition, Quotation $quotation): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        abort_unless($quotation->requisition_id === $requisition->id, 404);
        $this->materials->selectQuotation($quotation);

        return back()->with('success', 'Quotation chosen.');
    }

    public function destroyQuotation(Request $request, Project $project, Requisition $requisition, Quotation $quotation): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        abort_unless($quotation->requisition_id === $requisition->id, 404);
        $this->materials->deleteQuotation($quotation);

        return back()->with('success', 'Quotation removed.');
    }

    public function createOrder(Request $request, Project $project, Requisition $requisition, Quotation $quotation): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $requisition);
        abort_unless($quotation->requisition_id === $requisition->id, 404);
        $data = $request->validate(['expected_on' => ['nullable', 'date']]);
        $po = $this->materials->createOrder($requisition, $quotation, $request->user(), $data['expected_on'] ?? null);

        return back()->with('success', "{$po->po_no} ".($po->status === 'approved' ? 'approved.' : 'sent for approval.'));
    }

    // ───────────────────────── delivery (GRN) ─────────────────────────

    public function receiveForm(Request $request, Project $project, PurchaseOrder $po): Response
    {
        $project = $this->visible($request, $project);
        abort_unless($this->materials->ownsOrder($project, $po), 404);
        abort_unless(in_array($po->status, PurchaseOrder::RECEIVABLE, true), 403);
        $po->load(['vendor:id,name', 'lines.item:id,code,name,unit']);

        return Inertia::render('Construction/Materials/Receive', [
            'project' => $this->projectInfo($project),
            'po' => ['id' => $po->id, 'po_no' => $po->po_no, 'vendor' => $po->vendor?->name, 'total' => $po->total, 'expected_on' => $po->expected_on?->toDateString()],
            'lines' => $po->lines->map(fn ($l) => [
                'line_id' => $l->id, 'item' => $l->item?->name, 'code' => $l->item?->code, 'unit' => $l->item?->unit,
                'qty' => (float) $l->qty, 'received' => (float) $l->received_qty, 'remaining' => $l->remaining(), 'unit_cost' => (float) $l->unit_cost,
            ])->values(),
            'today' => today()->toDateString(),
        ]);
    }

    public function receive(Request $request, Project $project, PurchaseOrder $po): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($this->materials->ownsOrder($project, $po), 404);
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'challan_no' => ['nullable', 'string', 'max:60'],
            'truck_no' => ['nullable', 'string', 'max:40'],
            'quality' => ['required', Rule::in(Grn::QUALITY)],
            'note' => ['nullable', 'string', 'max:500'],
            'create_bill' => ['nullable', 'boolean'],
            'due_date' => ['nullable', 'date', 'after_or_equal:date'],
            'photo' => ['nullable', 'file', 'mimes:'.Grn::PHOTO_MIMES, 'max:'.Grn::PHOTO_KB],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        $data['create_bill'] = $request->boolean('create_bill', true);
        $grn = $this->materials->receive($project, $po, $data, $request->user(), $request->file('photo'));

        return redirect()->route('construction.projects.materials', [$project, 'tab' => 'receipts'])->with('success', "{$grn->stockDoc->doc_no} received.");
    }

    public function photo(Request $request, Project $project, Grn $grn): StreamedResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($grn->project_id === $project->id && $grn->photo_path && Storage::disk('local')->exists($grn->photo_path), 404);

        return Storage::disk('local')->response($grn->photo_path);
    }

    // ───────────────────────── issue ─────────────────────────

    public function issueForm(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $version = BoqVersion::query()->where('project_id', $project->id)->orderByDesc('version_no')->first();

        return Inertia::render('Construction/Materials/Issue', [
            'project' => $this->projectInfo($project),
            'stock' => collect($this->materials->stockOverview($project))->where('qty', '>', 0)->values(),
            'phases' => $project->phases()->get(['id', 'name', 'name_bn']),
            'workOrders' => \Modules\Construction\Models\WorkOrder::query()->where('project_id', $project->id)->where('status', 'approved')->with('vendor:id,name')->orderBy('id')->get()
                ->map(fn ($w) => ['id' => $w->id, 'wo_no' => $w->wo_no, 'title' => $w->title, 'vendor' => $w->vendor?->name])->values(),
            'boqItems' => $version ? BoqItem::query()->where('version_id', $version->id)->where('cost_head', 'material')->orderBy('seq')->get(['id', 'code', 'description']) : [],
            'today' => today()->toDateString(),
        ]);
    }

    public function issue(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'phase_id' => ['nullable', 'integer'],
            'work_order_id' => ['nullable', 'integer'],
            'floor' => ['nullable', 'string', 'max:40'],
            'issued_to' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:250'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'exists:core_items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.001', 'max:99999999'],
            'lines.*.boq_item_id' => ['nullable', 'integer'],
        ]);
        $issue = $this->materials->issue($project, $data, $request->user());

        return redirect()->route('construction.projects.materials', [$project, 'tab' => 'issues'])->with('success', "{$issue->stockDoc->doc_no} issued.");
    }

    // ───────────────────────── helpers ─────────────────────────

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    private function owned(Project $project, Requisition $requisition): void
    {
        abort_unless($requisition->project_id === $project->id, 404);
    }

    /** @return array<string, mixed> */
    private function projectInfo(Project $project): array
    {
        return ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()];
    }

    /** @return array<string, bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return [
            'manage' => $u->can('construction.materials.manage'),
            'decide' => $u->can('construction.projects.manage'),
            'purchase' => $u->can('core.purchasing.manage'),
        ];
    }
}