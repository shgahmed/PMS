<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\CashflowPlan;
use Modules\Construction\Models\Equipment;
use Modules\Construction\Models\FundingSource;
use Modules\Construction\Models\Meeting;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Rfi;
use Modules\Construction\Models\Risk;
use Modules\Construction\Models\VariationOrder;
use Modules\Construction\Models\WorkOrder;
use Modules\Construction\Services\ControlService;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Vendor;

/** Equipment, VO, RFI, meetings, risks, funding, cashflow and control reports. */
class ControlController extends Controller
{
    public function __construct(private readonly ControlService $control) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->whereIn('status', Project::OPEN)->orderBy('name')->get();

        return Inertia::render('Construction/Control/Index', [
            'projects' => $projects->map(function (Project $p) {
                $s = $this->control->snapshot($p);

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'equipment' => $s['equipment'], 'vo_pending' => $s['vo_pending'], 'rfi_open' => $s['rfi_open'],
                    'risks_open' => $s['risks_open'], 'funding_gap' => $s['funding_gap'],
                ];
            })->values(),
        ]);
    }

    public function hub(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $tabs = ['equipment', 'vo', 'rfi', 'meetings', 'risks', 'funding', 'cashflow', 'match', 'wastage', 'evm'];
        $tab = in_array($request->query('tab'), $tabs, true) ? $request->query('tab') : 'equipment';
        $canManage = $request->user()->can('construction.planning.manage') && $project->isOpen();
        $canDecide = $request->user()->can('construction.projects.manage');

        $payload = [
            'project' => $this->projectInfo($project),
            'tab' => $tab,
            'snapshot' => $this->control->snapshot($project),
            'canManage' => $canManage,
            'canDecide' => $canDecide,
            'today' => today()->toDateString(),
        ];

        if ($tab === 'equipment') {
            $payload['types'] = Equipment::TYPES;
            $payload['ownerships'] = Equipment::OWNERSHIPS;
            $payload['bases'] = Equipment::BASES;
            $payload['statuses'] = Equipment::STATUSES;
            $payload['phases'] = Phase::query()->where('project_id', $project->id)->orderBy('seq')->get(['id', 'name']);
            $payload['vendors'] = Vendor::query()->where('is_active', true)->orderBy('name')->limit(200)->get(['id', 'name']);
            $payload['equipment'] = Equipment::query()->where('project_id', $project->id)->with('supplier:id,name')->orderByDesc('id')->get()
                ->map(fn (Equipment $e) => [
                    'id' => $e->id, 'name' => $e->name, 'type' => $e->type, 'ownership' => $e->ownership,
                    'rent_rate' => $e->rent_rate, 'rent_basis' => $e->rent_basis, 'supplier' => $e->supplier?->name,
                    'supplier_id' => $e->supplier_id, 'in_date' => $e->in_date?->toDateString(), 'out_date' => $e->out_date?->toDateString(),
                    'status' => $e->status, 'hours' => (float) $e->usages()->sum('hours'),
                ])->values();
            $payload['rent_cost'] = $this->control->equipmentCost($project);
            $payload['rent_settlements'] = $this->control->rentSettlements($project);
            $payload['default_fuel_rate'] = $this->control->defaultFuelRate();
            $payload['payment_methods'] = array_values(array_filter(
                \Modules\Core\Models\Expense::METHODS,
                fn (string $m) => $m !== 'petty_cash',
            ));
        } elseif ($tab === 'vo') {
            $payload['categories'] = ExpenseCategory::query()->where('module', 'construction')->where('is_active', true)->orderBy('name')->get(['id', 'name']);
            $payload['workOrders'] = WorkOrder::query()->where('project_id', $project->id)->whereNotIn('status', ['draft', 'cancelled', 'rejected'])->orderByDesc('id')->limit(100)->get(['id', 'wo_no', 'title']);
            $payload['vos'] = VariationOrder::query()->where('project_id', $project->id)->with(['creator:id,name', 'approver:id,name', 'category:id,name'])->orderByDesc('id')->limit(100)->get()
                ->map(fn (VariationOrder $v) => [
                    'id' => $v->id, 'vo_no' => $v->vo_no, 'description' => $v->description, 'cost_impact' => $v->cost_impact,
                    'time_impact_days' => $v->time_impact_days, 'status' => $v->status, 'category' => $v->category?->name,
                    'by' => $v->creator?->name, 'approver' => $v->approver?->name, 'decided_at' => $v->decided_at?->format('Y-m-d'),
                ])->values();
        } elseif ($tab === 'rfi') {
            $payload['rfis'] = Rfi::query()->where('project_id', $project->id)->with('raiser:id,name')->orderByDesc('id')->limit(100)->get()
                ->map(fn (Rfi $r) => [
                    'id' => $r->id, 'rfi_no' => $r->rfi_no, 'subject' => $r->subject, 'to_person' => $r->to_person,
                    'question' => $r->question, 'reply' => $r->reply, 'status' => $r->status,
                    'due' => $r->due_date?->toDateString(), 'by' => $r->raiser?->name,
                ])->values();
        } elseif ($tab === 'meetings') {
            $payload['meetings'] = Meeting::query()->where('project_id', $project->id)->orderByDesc('date')->limit(50)->get()
                ->map(fn (Meeting $m) => [
                    'id' => $m->id, 'date' => $m->date->toDateString(), 'title' => $m->title,
                    'attendees' => $m->attendees, 'minutes' => $m->minutes, 'action_items' => $m->action_items,
                ])->values();
        } elseif ($tab === 'risks') {
            $payload['people'] = User::query()->where('is_active', true)->orderBy('name')->limit(200)->get(['id', 'name']);
            $payload['statuses'] = Risk::STATUSES;
            $payload['risks'] = Risk::query()->where('project_id', $project->id)->with('owner:id,name')->orderByDesc('id')->get()
                ->map(fn (Risk $r) => [
                    'id' => $r->id, 'description' => $r->description, 'probability' => $r->probability, 'impact' => $r->impact,
                    'score' => $r->score(), 'mitigation' => $r->mitigation, 'status' => $r->status, 'owner' => $r->owner?->name, 'owner_id' => $r->owner_id,
                ])->sortByDesc('score')->values();
        } elseif ($tab === 'funding') {
            $payload['types'] = FundingSource::TYPES;
            $payload['sources'] = FundingSource::query()->where('project_id', $project->id)->orderByDesc('id')->get()
                ->map(fn (FundingSource $f) => [
                    'id' => $f->id, 'source_type' => $f->source_type, 'name' => $f->name, 'amount' => $f->amount,
                    'received' => $f->received, 'remaining' => $f->remaining(), 'interest_rate' => $f->interest_rate,
                    'date' => $f->date?->toDateString(),
                ])->values();
        } elseif ($tab === 'cashflow') {
            $payload['rows'] = CashflowPlan::query()->where('project_id', $project->id)->orderBy('month')->get()
                ->map(fn (CashflowPlan $c) => [
                    'id' => $c->id, 'month' => $c->month, 'planned_outflow' => $c->planned_outflow, 'planned_inflow' => $c->planned_inflow,
                    'actual_outflow' => $c->actual_outflow, 'actual_inflow' => $c->actual_inflow, 'net_planned' => $c->netPlanned(),
                ])->values();
        } elseif ($tab === 'match') {
            $payload['rows'] = $this->control->threeWayMatch($project);
        } elseif ($tab === 'wastage') {
            $payload['rows'] = $this->control->wastageReport($project);
        } else {
            $payload['evm'] = $this->control->evm($project);
        }

        return Inertia::render('Construction/Control/Hub', $payload);
    }

    public function storeEquipment(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(Equipment::TYPES)],
            'ownership' => ['required', Rule::in(Equipment::OWNERSHIPS)],
            'rent_rate' => ['nullable', 'numeric', 'min:0'],
            'rent_basis' => ['nullable', Rule::in(Equipment::BASES)],
            'supplier_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'in_date' => ['nullable', 'date'],
            'out_date' => ['nullable', 'date', 'after_or_equal:in_date'],
            'status' => ['nullable', Rule::in(Equipment::STATUSES)],
        ]);
        $this->control->saveEquipment($project, $data);

        return back()->with('success', 'Equipment saved.');
    }

    public function updateEquipment(Request $request, Project $project, Equipment $equipment): RedirectResponse
    {
        $this->ownedEq($this->visible($request, $project), $equipment);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(Equipment::TYPES)],
            'ownership' => ['required', Rule::in(Equipment::OWNERSHIPS)],
            'rent_rate' => ['nullable', 'numeric', 'min:0'],
            'rent_basis' => ['nullable', Rule::in(Equipment::BASES)],
            'supplier_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'in_date' => ['nullable', 'date'],
            'out_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(Equipment::STATUSES)],
        ]);
        $this->control->saveEquipment($project, $data, $equipment);

        return back()->with('success', 'Equipment updated.');
    }

    public function storeUsage(Request $request, Project $project, Equipment $equipment): RedirectResponse
    {
        $this->ownedEq($this->visible($request, $project), $equipment);
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'fuel_litre' => ['nullable', 'numeric', 'min:0'],
            'operator' => ['nullable', 'string', 'max:100'],
            'phase_id' => ['nullable', 'integer'],
        ]);
        $this->control->logUsage($equipment, $data, $request->user());

        return back()->with('success', 'Usage logged.');
    }

    public function settleRent(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $methods = array_values(array_filter(
            \Modules\Core\Models\Expense::METHODS,
            fn (string $m) => $m !== 'petty_cash',
        ));
        $data = $request->validate([
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from', 'before_or_equal:today'],
            'payment_method' => ['required', Rule::in($methods)],
            'fuel_rate' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $this->control->settleEquipmentRent($project, $data, $request->user());

        return redirect()->route('construction.projects.control', [$project, 'tab' => 'equipment'])
            ->with('success', 'Equipment rent posted to expenses.');
    }

    public function storeVo(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:5000'],
            'cost_impact' => ['nullable', 'numeric'],
            'time_impact_days' => ['nullable', 'integer', 'min:-365', 'max:365'],
            'work_order_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer', 'exists:core_expense_categories,id'],
        ]);
        $this->control->createVo($project, $data, $request->user());

        return redirect()->route('construction.projects.control', [$project, 'tab' => 'vo'])->with('success', 'Variation opened.');
    }

    public function decideVo(Request $request, Project $project, VariationOrder $vo): RedirectResponse
    {
        abort_unless($request->user()->can('construction.projects.manage'), 403);
        $this->ownedVo($this->visible($request, $project), $vo);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:250']]);
        $this->control->decideVo($vo, (bool) $data['approve'], $data['note'] ?? null, $request->user());

        return back()->with('success', $data['approve'] ? 'Variation approved; budget updated.' : 'Variation rejected.');
    }

    public function storeRfi(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:180'],
            'question' => ['required', 'string', 'max:5000'],
            'to_person' => ['nullable', 'string', 'max:120'],
            'due_date' => ['nullable', 'date'],
        ]);
        $this->control->createRfi($project, $data, $request->user());

        return redirect()->route('construction.projects.control', [$project, 'tab' => 'rfi'])->with('success', 'RFI opened.');
    }

    public function answerRfi(Request $request, Project $project, Rfi $rfi): RedirectResponse
    {
        $this->ownedRfi($this->visible($request, $project), $rfi);
        $data = $request->validate([
            'reply' => ['required', 'string', 'max:5000'],
            'status' => ['nullable', Rule::in(['answered', 'closed'])],
        ]);
        $this->control->answerRfi($rfi, $data);

        return back()->with('success', 'Reply saved.');
    }

    public function storeMeeting(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'date' => ['required', 'date'],
            'title' => ['nullable', 'string', 'max:150'],
            'attendees' => ['nullable', 'string', 'max:2000'],
            'minutes' => ['nullable', 'string', 'max:10000'],
            'action_items' => ['nullable', 'string', 'max:5000'],
        ]);
        $this->control->saveMeeting($project, $data, $request->user());

        return back()->with('success', 'Meeting saved.');
    }

    public function storeRisk(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'probability' => ['required', 'integer', 'min:1', 'max:5'],
            'impact' => ['required', 'integer', 'min:1', 'max:5'],
            'mitigation' => ['nullable', 'string', 'max:255'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', Rule::in(Risk::STATUSES)],
        ]);
        $this->control->saveRisk($project, $data);

        return back()->with('success', 'Risk saved.');
    }

    public function updateRisk(Request $request, Project $project, Risk $risk): RedirectResponse
    {
        $this->ownedRisk($this->visible($request, $project), $risk);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'probability' => ['required', 'integer', 'min:1', 'max:5'],
            'impact' => ['required', 'integer', 'min:1', 'max:5'],
            'mitigation' => ['nullable', 'string', 'max:255'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(Risk::STATUSES)],
        ]);
        $this->control->saveRisk($project, $data, $risk);

        return back()->with('success', 'Risk updated.');
    }

    public function storeFunding(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'source_type' => ['required', Rule::in(FundingSource::TYPES)],
            'name' => ['nullable', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'min:0'],
            'received' => ['nullable', 'numeric', 'min:0'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'date' => ['nullable', 'date'],
        ]);
        $this->control->saveFunding($project, $data);

        return back()->with('success', 'Funding source saved.');
    }

    public function storeCashflow(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'planned_outflow' => ['nullable', 'numeric', 'min:0'],
            'planned_inflow' => ['nullable', 'numeric', 'min:0'],
            'actual_outflow' => ['nullable', 'numeric', 'min:0'],
            'actual_inflow' => ['nullable', 'numeric', 'min:0'],
            'refresh_actual' => ['nullable', 'boolean'],
        ]);
        if ($request->boolean('refresh_actual')) {
            $this->control->refreshCashflowActuals($project, $data['month']);
        } else {
            $this->control->saveCashflow($project, $data);
        }

        return back()->with('success', 'Cash flow saved.');
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    private function ownedEq(Project $project, Equipment $equipment): void
    {
        abort_unless($equipment->project_id === $project->id, 404);
    }

    private function ownedVo(Project $project, VariationOrder $vo): void
    {
        abort_unless($vo->project_id === $project->id, 404);
    }

    private function ownedRfi(Project $project, Rfi $rfi): void
    {
        abort_unless($rfi->project_id === $project->id, 404);
    }

    private function ownedRisk(Project $project, Risk $risk): void
    {
        abort_unless($risk->project_id === $project->id, 404);
    }

    /** @return array<string, mixed> */
    private function projectInfo(Project $project): array
    {
        return ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()];
    }
}
