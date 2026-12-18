<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\Measurement;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\RaBill;
use Modules\Construction\Models\WorkOrder;
use Modules\Construction\Services\WorkOrderService;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Contractors: work orders, the measurement book, running-account (RA) bills and the contractor ledger. */
class WorkOrderController extends Controller
{
    public function __construct(private readonly WorkOrderService $orders) {}

    /** All work orders of the projects the user may see. */
    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->get(['id', 'code', 'name']);
        $filter = $request->integer('project') ?: null;

        $list = WorkOrder::query()->whereIn('project_id', $projects->pluck('id'))->when($filter, fn ($q) => $q->where('project_id', $filter))
            ->with(['vendor:id,name', 'project:id,code,name'])->orderByDesc('id')->limit(300)->get();

        return Inertia::render('Construction/WorkOrders/Index', [
            'projects' => $projects,
            'filter' => $filter,
            'orders' => $list->map(function (WorkOrder $wo) {
                $s = in_array($wo->status, ['approved', 'completed'], true) ? $this->orders->summary($wo) : null;

                return [
                    'id' => $wo->id, 'project_id' => $wo->project_id, 'project' => $wo->project?->name, 'wo_no' => $wo->wo_no, 'title' => $wo->title, 'type' => $wo->type,
                    'vendor' => $wo->vendor?->name, 'status' => $wo->status, 'total' => $wo->total,
                    'percent' => $s['percent'] ?? 0, 'billed' => $s['billed'] ?? 0, 'paid' => $s['paid'] ?? 0,
                ];
            })->values(),
            'can' => $this->can($request),
        ]);
    }

    /** Pick a project to open its contractor ledger. */
    public function ledgers(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->limit(300)->get();

        return Inertia::render('Construction/WorkOrders/Ledgers', [
            'projects' => $projects->map(function (Project $p) {
                $active = WorkOrder::query()->where('project_id', $p->id)->whereNotIn('status', ['draft', 'rejected', 'cancelled']);

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'orders' => (clone $active)->count(),
                    'contractors' => (clone $active)->whereNotNull('vendor_id')->pluck('vendor_id')->unique()->count(),
                ];
            })->values(),
        ]);
    }

    /** What we owe each contractor of a project. */
    public function ledger(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $rows = [];
        foreach (WorkOrder::query()->where('project_id', $project->id)->whereNotIn('status', ['draft', 'rejected', 'cancelled'])->with('vendor:id,name')->orderBy('id')->get() as $wo) {
            $s = $this->orders->summary($wo);
            $r = &$rows[$wo->vendor_id];
            $r ??= ['vendor_id' => $wo->vendor_id, 'vendor' => $wo->vendor?->name, 'orders' => 0, 'total' => 0.0, 'billed' => 0.0, 'net_billed' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'retention_held' => 0.0, 'advance_open' => 0.0, 'committed' => 0.0];
            $r['orders']++;
            $r['total'] += $s['total'];
            $r['billed'] += $s['billed'];
            $r['net_billed'] += $s['net_billed'];
            $r['paid'] += $s['paid'];
            $r['unpaid'] += $s['unpaid'];
            $r['retention_held'] += $s['retention_held'];
            $r['advance_open'] += $wo->status === 'approved' ? $this->orders->advanceOutstanding($wo) : 0;
            $r['committed'] += $s['committed'];
            unset($r);
        }

        return Inertia::render('Construction/WorkOrders/Ledger', [
            'project' => $this->projectInfo($project),
            'rows' => collect($rows)->map(fn ($r) => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $r))->sortBy('vendor')->values(),
        ]);
    }

    // ───────────────────────── work order ─────────────────────────

    public function create(Request $request, Project $project): Response
    {
        return $this->form($request, $this->visible($request, $project), null);
    }

    public function edit(Request $request, Project $project, WorkOrder $workOrder): Response
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $workOrder);
        abort_unless($workOrder->isEditable(), 403);

        return $this->form($request, $project, $workOrder->load('items'));
    }

    private function form(Request $request, Project $project, ?WorkOrder $wo): Response
    {
        return Inertia::render('Construction/WorkOrders/Form', [
            'project' => $this->projectInfo($project),
            'workOrder' => $wo ? [
                'id' => $wo->id, 'wo_no' => $wo->wo_no, 'vendor_id' => $wo->vendor_id, 'phase_id' => $wo->phase_id, 'title' => $wo->title, 'type' => $wo->type,
                'start_date' => $wo->start_date?->toDateString(), 'end_date' => $wo->end_date?->toDateString(), 'advance_percent' => (float) $wo->advance_percent,
                'retention_percent' => (float) $wo->retention_percent, 'tax_percent' => (float) $wo->tax_percent, 'terms' => $wo->terms, 'decision_note' => $wo->status === 'rejected' ? $wo->decision_note : null,
                'items' => $wo->items->map(fn ($i) => ['description' => $i->description, 'unit' => $i->unit, 'qty' => (float) $i->qty, 'rate' => (float) $i->rate, 'boq_item_id' => $i->boq_item_id])->values(),
            ] : null,
            'types' => WorkOrder::TYPES,
            'vendors' => Vendor::query()->where('is_active', true)->orderByRaw("case when type = 'contractor' then 0 else 1 end")->orderBy('name')->get(['id', 'name', 'type']),
            'phases' => $project->phases()->get(['id', 'name', 'name_bn']),
            'boqItems' => BoqItem::query()->where('project_id', $project->id)->whereIn('cost_head', ['contractor', 'labour'])->orderBy('seq')->limit(500)->get(['id', 'code', 'description', 'unit', 'qty', 'rate']),
            'defaults' => ['tax' => (float) config('cpms.construction.default_tax_percent', 0), 'retention' => (float) config('cpms.construction.default_retention_percent', 5)],
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $wo = $this->orders->save($project, $this->validated($request), $request->user());
        if ($request->boolean('send')) {
            $this->orders->submit($wo, $request->user());
        }

        return redirect()->route('construction.projects.workorders.show', [$project, $wo])->with('success', $request->boolean('send') ? 'Work order sent for approval.' : 'Work order saved.');
    }

    public function update(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $workOrder);
        $wo = $this->orders->save($project, $this->validated($request), $request->user(), $workOrder);
        if ($request->boolean('send')) {
            $this->orders->submit($wo, $request->user());
        }

        return redirect()->route('construction.projects.workorders.show', [$project, $wo])->with('success', $request->boolean('send') ? 'Work order sent for approval.' : 'Work order saved.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:core_vendors,id'],
            'title' => ['required', 'string', 'max:200'],
            'type' => ['required', Rule::in(WorkOrder::TYPES)],
            'phase_id' => ['nullable', 'integer'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'advance_percent' => ['nullable', 'numeric', 'between:0,100'],
            'retention_percent' => ['nullable', 'numeric', 'between:0,30'],
            'tax_percent' => ['nullable', 'numeric', 'between:0,30'],
            'terms' => ['nullable', 'string', 'max:3000'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.description' => ['required', 'string', 'max:250'],
            'items.*.unit' => ['nullable', 'string', 'max:20'],
            'items.*.qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'items.*.rate' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'items.*.boq_item_id' => ['nullable', 'integer'],
        ]);
    }

    public function show(Request $request, Project $project, WorkOrder $workOrder): Response
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $workOrder);
        $wo = $workOrder->load(['vendor:id,name', 'phase:id,name,name_bn', 'creator:id,name', 'decider:id,name']);
        $summary = $this->orders->summary($wo);

        $links = $wo->bills()->get();
        $vendorBills = VendorBill::query()->whereIn('id', $links->pluck('vendor_bill_id'))->withPaid()->get()->keyBy('id');

        return Inertia::render('Construction/WorkOrders/Show', [
            'project' => $this->projectInfo($project),
            'workOrder' => [
                'id' => $wo->id, 'wo_no' => $wo->wo_no, 'title' => $wo->title, 'type' => $wo->type, 'status' => $wo->status, 'vendor' => $wo->vendor?->name,
                'phase' => $wo->phase?->name, 'phase_bn' => $wo->phase?->name_bn, 'start_date' => $wo->start_date?->toDateString(), 'end_date' => $wo->end_date?->toDateString(),
                'total' => $wo->total, 'advance_percent' => (float) $wo->advance_percent, 'retention_percent' => (float) $wo->retention_percent, 'tax_percent' => (float) $wo->tax_percent,
                'terms' => $wo->terms, 'by' => $wo->creator?->name, 'decided_by' => $wo->decider?->name, 'decided_at' => $wo->decided_at?->format('Y-m-d H:i'), 'decision_note' => $wo->decision_note,
                'editable' => $wo->isEditable(), 'running' => $wo->isRunning(),
            ],
            'summary' => $summary,
            'items' => $this->orders->progress($wo),
            'measurements' => $wo->measurements()->with(['item:id,description,unit', 'measurer:id,name', 'certifier:id,name'])->limit(200)->get()->map(fn (Measurement $m) => [
                'id' => $m->id, 'date' => $m->date?->toDateString(), 'item' => $m->item?->description, 'unit' => $m->item?->unit, 'floor' => $m->floor, 'qty' => (float) $m->qty, 'note' => $m->note,
                'status' => $m->status, 'photo' => (bool) $m->photo_path, 'by' => $m->measurer?->name, 'certified_by' => $m->certifier?->name, 'certify_note' => $m->certify_note, 'billed' => (bool) $m->ra_bill_id,
            ])->values(),
            'bills' => $wo->raBills()->get()->map(fn (RaBill $b) => [
                'id' => $b->id, 'bill_no' => $b->bill_no, 'seq' => $b->seq, 'bill_date' => $b->bill_date?->toDateString(), 'status' => $b->status,
                'gross_this' => $b->gross_this, 'net' => $b->net,
                'pay_state' => $b->vendor_bill_id ? $vendorBills->get($b->vendor_bill_id)?->paymentState() : null,
            ])->values(),
            'vendorBills' => $links->map(fn ($l) => [
                'id' => $l->vendor_bill_id, 'kind' => $l->kind, 'bill_no' => $vendorBills->get($l->vendor_bill_id)?->bill_no, 'amount' => $vendorBills->get($l->vendor_bill_id)?->amount,
                'state' => $vendorBills->get($l->vendor_bill_id)?->paymentState(),
            ])->values(),
            'canBill' => $wo->isRunning() && ! $wo->raBills()->whereIn('status', RaBill::OPEN)->exists(),
            'advanceOutstanding' => $this->orders->advanceOutstanding($wo),
            'can' => $this->can($request),
            'today' => today()->toDateString(),
        ]);
    }

    public function submit(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        $this->orders->submit($workOrder, $request->user());

        return back()->with('success', 'Work order sent for approval.');
    }

    public function decide(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:250']]);
        $this->orders->decide($workOrder, $data['decision'] === 'approve', $data['note'] ?? null, $request->user());

        return back()->with('success', $data['decision'] === 'approve' ? 'Work order approved.' : 'Work order rejected.');
    }

    public function cancel(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        $this->orders->cancel($workOrder);

        return back()->with('success', 'Work order cancelled.');
    }

    public function complete(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        $this->orders->complete($workOrder);

        return back()->with('success', 'Work order completed.');
    }

    public function releaseRetention(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:99999999999']]);
        $this->orders->releaseRetention($workOrder, isset($data['amount']) ? (float) $data['amount'] : null, $request->user());

        return back()->with('success', 'Retention released. The bill is in payables.');
    }

    // ───────────────────────── measurement book ─────────────────────────

    public function storeMeasurement(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        $data = $request->validate([
            'wo_item_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'floor' => ['nullable', 'string', 'max:40'],
            'qty' => ['required', 'numeric', 'min:0.001', 'max:99999999'],
            'note' => ['nullable', 'string', 'max:250'],
            'photo' => ['nullable', 'file', 'mimes:'.Measurement::PHOTO_MIMES, 'max:'.Measurement::PHOTO_KB],
        ]);
        $this->orders->record($workOrder, $data, $request->user(), $request->file('photo'));

        return back()->with('success', 'Measurement recorded.');
    }

    public function certifyMeasurement(Request $request, Project $project, WorkOrder $workOrder, Measurement $measurement): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        abort_unless($measurement->work_order_id === $workOrder->id, 404);
        $data = $request->validate(['decision' => ['required', Rule::in(['certify', 'reject'])], 'note' => ['nullable', 'string', 'max:250']]);
        $this->orders->certify($measurement, $data['decision'] === 'certify', $data['note'] ?? null, $request->user());

        return back()->with('success', $data['decision'] === 'certify' ? 'Measurement certified.' : 'Measurement rejected.');
    }

    public function destroyMeasurement(Request $request, Project $project, WorkOrder $workOrder, Measurement $measurement): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        abort_unless($measurement->work_order_id === $workOrder->id, 404);
        $this->orders->deleteMeasurement($measurement);

        return back()->with('success', 'Measurement deleted.');
    }

    public function photo(Request $request, Project $project, WorkOrder $workOrder, Measurement $measurement): StreamedResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        abort_unless($measurement->work_order_id === $workOrder->id && $measurement->photo_path && Storage::disk('local')->exists($measurement->photo_path), 404);

        return Storage::disk('local')->response($measurement->photo_path);
    }

    // ───────────────────────── RA bill ─────────────────────────

    public function createBill(Request $request, Project $project, WorkOrder $workOrder): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $workOrder);
        $bill = $this->orders->createBill($workOrder, $request->user());

        return redirect()->route('construction.projects.workorders.bills.show', [$project, $workOrder, $bill])->with('success', 'Bill made from the certified work.');
    }

    public function showBill(Request $request, Project $project, WorkOrder $workOrder, RaBill $bill): Response
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $workOrder);
        abort_unless($bill->work_order_id === $workOrder->id, 404);
        $bill->load(['lines.item:id,description,unit', 'creator:id,name', 'decider:id,name']);

        return Inertia::render('Construction/WorkOrders/Bill', [
            'project' => $this->projectInfo($project),
            'workOrder' => ['id' => $workOrder->id, 'wo_no' => $workOrder->wo_no, 'title' => $workOrder->title, 'advance_percent' => (float) $workOrder->advance_percent, 'retention_percent' => (float) $workOrder->retention_percent, 'tax_percent' => (float) $workOrder->tax_percent],
            'bill' => [
                'id' => $bill->id, 'bill_no' => $bill->bill_no, 'seq' => $bill->seq, 'status' => $bill->status, 'bill_date' => $bill->bill_date?->toDateString(),
                'gross_to_date' => $bill->gross_to_date, 'previous_gross' => $bill->previous_gross, 'gross_this' => $bill->gross_this, 'advance_recovery' => $bill->advance_recovery,
                'retention' => $bill->retention, 'tax' => $bill->tax, 'material_deduction' => $bill->material_deduction, 'other_deduction' => $bill->other_deduction, 'other_note' => $bill->other_note,
                'net' => $bill->net, 'notes' => $bill->notes, 'by' => $bill->creator?->name, 'decided_by' => $bill->decider?->name, 'decided_at' => $bill->decided_at?->format('Y-m-d H:i'),
                'decision_note' => $bill->decision_note, 'vendor_bill_id' => $bill->vendor_bill_id,
            ],
            'lines' => $bill->lines->map(fn ($l) => [
                'id' => $l->id, 'item' => $l->item?->description, 'unit' => $l->item?->unit, 'cum_qty' => (float) $l->cum_qty, 'prev_qty' => (float) $l->prev_qty, 'this_qty' => (float) $l->this_qty,
                'rate' => (float) $l->rate, 'amount' => $l->amount,
            ])->values(),
            'materialAvailable' => $this->orders->materialAvailable($workOrder, $bill->id),
            'can' => $this->can($request),
        ]);
    }

    public function updateBill(Request $request, Project $project, WorkOrder $workOrder, RaBill $bill): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        abort_unless($bill->work_order_id === $workOrder->id, 404);
        $data = $request->validate([
            'bill_date' => ['required', 'date'],
            'material_deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'other_deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'other_note' => ['nullable', 'string', 'max:250'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->orders->updateBill($bill, $data);

        return back()->with('success', 'Bill saved.');
    }

    public function submitBill(Request $request, Project $project, WorkOrder $workOrder, RaBill $bill): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        abort_unless($bill->work_order_id === $workOrder->id, 404);
        $this->orders->submitBill($bill, $request->user());

        return back()->with('success', 'Bill sent for approval.');
    }

    public function decideBill(Request $request, Project $project, WorkOrder $workOrder, RaBill $bill): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $workOrder);
        abort_unless($bill->work_order_id === $workOrder->id, 404);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:250']]);
        $this->orders->decideBill($bill, $data['decision'] === 'approve', $data['note'] ?? null, $request->user());

        return back()->with('success', $data['decision'] === 'approve' ? 'Bill approved. It is in payables now.' : 'Bill rejected.');
    }

    public function cancelBill(Request $request, Project $project, WorkOrder $workOrder, RaBill $bill): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->owned($project, $workOrder);
        abort_unless($bill->work_order_id === $workOrder->id, 404);
        $this->orders->cancelBill($bill);

        return redirect()->route('construction.projects.workorders.show', [$project, $workOrder])->with('success', 'Bill cancelled.');
    }

    // ───────────────────────── helpers ─────────────────────────

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    private function owned(Project $project, WorkOrder $workOrder): void
    {
        abort_unless($workOrder->project_id === $project->id, 404);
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
            'manage' => $u->can('construction.workorders.manage'),
            'decide' => $u->can('construction.projects.manage'),
            'approve_bill' => $u->can('construction.rabills.approve'),
            'record' => $u->can('construction.measurements.record'),
            'certify' => $u->can('construction.measurements.certify'),
        ];
    }
}