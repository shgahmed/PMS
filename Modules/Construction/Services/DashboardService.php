<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Construction\Models\DailyReport;
use Modules\Construction\Models\LabourPayment;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Requisition;
use Modules\Construction\Models\WorkOrder;
use Modules\Core\Models\PurchaseOrder;

/**
 * The construction home screen: how the projects are going, what is waiting, and today's reports.
 */
class DashboardService
{
    public function __construct(
        private readonly ProjectService $projects,
        private readonly BudgetService $budgets,
        private readonly MaterialService $materials,
        private readonly LabourService $labour,
        private readonly SiteReportService $reports,
        private readonly QualityService $quality,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user, ?Carbon $now = null): array
    {
        $now ??= today();
        $list = Project::query()->visibleTo($user)->whereIn('status', Project::OPEN)->with('building:id,name')->orderBy('name')->get();

        $cards = $list->map(fn (Project $p) => $this->projectCard($p, $now))->values();

        return [
            'today' => $now->toDateString(),
            'summary' => [
                'projects' => $cards->count(),
                'behind' => $cards->where('behind', true)->count(),
                'budget_warn' => $cards->whereIn('budget_state', ['warn', 'over'])->count(),
                'waiting_reports' => $cards->sum('report_waiting'),
                'pending_approvals' => $cards->sum(fn ($c) => $c['pending']['requisitions'] + $c['pending']['work_orders'] + $c['pending']['ra_bills'] + $c['pending']['reports']),
            ],
            'projects' => $cards,
            'pending' => $this->pendingList($list),
            'reports_today' => $this->reportsToday($list, $now),
        ];
    }

    /** @return array<string, mixed> */
    private function projectCard(Project $project, Carbon $now): array
    {
        $planned = $this->projects->plannedProgress($project, $now);
        $actual = (float) $project->progress;
        $budget = $this->budgets->report($project);
        $labour = $this->labour->snapshot($project, $now);
        $qc = $this->quality->snapshot($project, $now);
        $report = DailyReport::query()->where('project_id', $project->id)->whereDate('report_date', $now)->first();
        $low = collect($this->materials->stockOverview($project))->where('low', true)->count();

        $pendingReq = Requisition::query()->where('project_id', $project->id)->where('status', 'submitted')->count();
        $pendingWo = WorkOrder::query()->where('project_id', $project->id)->where('status', 'submitted')->count();
        $pendingRa = DB::table('cons_ra_bills as b')->join('cons_work_orders as w', 'w.id', '=', 'b.work_order_id')
            ->where('w.project_id', $project->id)->where('b.status', 'submitted')->count();
        $pendingReports = DailyReport::query()->where('project_id', $project->id)->where('status', 'submitted')->count();

        return [
            'id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status,
            'progress' => $actual, 'planned' => $planned, 'behind' => $planned !== null && $actual + 0.05 < $planned,
            'budget' => $budget['total']['budget'], 'committed' => $budget['total']['committed'], 'actual' => $budget['total']['actual'],
            'budget_percent' => $budget['total']['percent'], 'budget_state' => $budget['total']['state'],
            'labour' => $labour, 'low_stock' => $low, 'quality' => $qc,
            'report_status' => $report?->status, 'report_waiting' => $report ? 0 : 1,
            'pending' => ['requisitions' => $pendingReq, 'work_orders' => $pendingWo, 'ra_bills' => $pendingRa, 'reports' => $pendingReports, 'ncr' => $qc['ncr_open']],
        ];
    }

    /** @param  \Illuminate\Support\Collection<int, Project>  $projects @return list<array<string, mixed>> */
    private function pendingList($projects): array
    {
        $ids = $projects->pluck('id');
        $names = $projects->pluck('name', 'id');
        $out = [];

        foreach (Requisition::query()->whereIn('project_id', $ids)->where('status', 'submitted')->orderBy('id')->limit(20)->get() as $r) {
            $out[] = ['kind' => 'requisition', 'project_id' => $r->project_id, 'project' => $names[$r->project_id] ?? '', 'label' => $r->req_no, 'url' => "/construction/projects/{$r->project_id}/materials/requisitions/{$r->id}"];
        }
        foreach (WorkOrder::query()->whereIn('project_id', $ids)->where('status', 'submitted')->orderBy('id')->limit(20)->get() as $w) {
            $out[] = ['kind' => 'work_order', 'project_id' => $w->project_id, 'project' => $names[$w->project_id] ?? '', 'label' => $w->wo_no.' — '.$w->title, 'url' => "/construction/projects/{$w->project_id}/workorders/{$w->id}"];
        }
        $bills = DB::table('cons_ra_bills as b')->join('cons_work_orders as w', 'w.id', '=', 'b.work_order_id')
            ->whereIn('w.project_id', $ids)->where('b.status', 'submitted')
            ->select('b.id', 'b.bill_no', 'w.id as wo_id', 'w.project_id')->orderBy('b.id')->limit(20)->get();
        foreach ($bills as $b) {
            $out[] = ['kind' => 'ra_bill', 'project_id' => $b->project_id, 'project' => $names[$b->project_id] ?? '', 'label' => $b->bill_no, 'url' => "/construction/projects/{$b->project_id}/workorders/{$b->wo_id}/bills/{$b->id}"];
        }
        foreach (DailyReport::query()->whereIn('project_id', $ids)->where('status', 'submitted')->orderBy('report_date')->limit(20)->get() as $r) {
            $out[] = ['kind' => 'site_report', 'project_id' => $r->project_id, 'project' => $names[$r->project_id] ?? '', 'label' => $r->report_date->toDateString(), 'url' => "/construction/projects/{$r->project_id}/site-reports/{$r->id}"];
        }

        return $out;
    }

    /** @param  \Illuminate\Support\Collection<int, Project>  $projects @return list<array<string, mixed>> */
    private function reportsToday($projects, Carbon $now): array
    {
        $done = DailyReport::query()->whereIn('project_id', $projects->pluck('id'))->whereDate('report_date', $now)->get()->keyBy('project_id');

        return $projects->map(fn (Project $p) => [
            'id' => $p->id, 'name' => $p->name, 'status' => $done->get($p->id)?->status, 'report_id' => $done->get($p->id)?->id,
        ])->values()->all();
    }

    /**
     * Progress heat: each phase of a project with progress and planned dates.
     *
     * @return array{project: array<string, mixed>, phases: list<array<string, mixed>>, floors: list<array<string, mixed>>}
     */
    public function progressReport(Project $project): array
    {
        $phases = $project->phases()->with('tasks')->orderBy('seq')->get();
        $planned = $this->projects->plannedProgress($project);

        // floor heat from BOQ items that name a floor, using issued material value vs BOQ amount (rough)
        $floors = DB::table('cons_boq_items as b')
            ->leftJoin('cons_issue_lines as l', 'l.boq_item_id', '=', 'b.id')
            ->where('b.project_id', $project->id)->whereNotNull('b.floor')->where('b.floor', '!=', '')
            ->selectRaw('b.floor, sum(b.amount) as boq, coalesce(sum(l.qty * l.unit_cost), 0) as used')
            ->groupBy('b.floor')->orderBy('b.floor')->get()
            ->map(fn ($r) => [
                'floor' => $r->floor, 'boq' => round((float) $r->boq, 2), 'used' => round((float) $r->used, 2),
                'percent' => (float) $r->boq > 0 ? round((float) $r->used / (float) $r->boq * 100, 1) : 0.0,
            ])->all();

        return [
            'project' => ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'progress' => (float) $project->progress, 'planned' => $planned, 'status' => $project->status],
            'phases' => $phases->map(fn (Phase $p) => [
                'id' => $p->id, 'name' => $p->name, 'name_bn' => $p->name_bn, 'weight' => (float) $p->weight, 'progress' => (float) $p->progress,
                'planned_start' => $p->planned_start?->toDateString(), 'planned_end' => $p->planned_end?->toDateString(),
                'tasks' => $p->tasks->count(),
            ])->values()->all(),
            'floors' => $floors,
        ];
    }

    /**
     * Labour cost of a project over a period.
     *
     * @return array{paid: float, owed: float, by_skill: list<array<string, mixed>>, payments: list<array<string, mixed>>}
     */
    public function labourReport(Project $project, ?string $from = null, ?string $to = null): array
    {
        $from = $from ? Carbon::parse($from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $to ? Carbon::parse($to)->toDateString() : today()->toDateString();

        $payments = LabourPayment::query()->where('project_id', $project->id)->where('status', 'paid')
            ->whereBetween('paid_on', [$from, $to])->with('lines.labour:id,name,skill,team')->orderByDesc('paid_on')->get();

        $bySkill = [];
        foreach ($payments as $pay) {
            foreach ($pay->lines as $line) {
                $skill = $line->labour?->skill ?? 'other';
                $bySkill[$skill] = ($bySkill[$skill] ?? 0) + (float) $line->amount;
            }
        }

        return [
            'from' => $from, 'to' => $to,
            'paid' => round((float) $payments->sum('total'), 2),
            'owed' => $this->labour->committed($project),
            'by_skill' => collect($bySkill)->map(fn ($v, $k) => ['skill' => $k, 'amount' => round($v, 2)])->sortByDesc('amount')->values()->all(),
            'payments' => $payments->map(fn (LabourPayment $p) => [
                'id' => $p->id, 'pay_no' => $p->pay_no, 'from' => $p->period_from->toDateString(), 'to' => $p->period_to->toDateString(),
                'paid_on' => $p->paid_on?->toDateString(), 'total' => $p->total, 'method' => $p->payment_method,
            ])->values()->all(),
            'snapshot' => $this->labour->snapshot($project),
        ];
    }

    /**
     * Material: stock, issues, and open purchase orders of a project.
     *
     * @return array<string, mixed>
     */
    public function materialReport(Project $project): array
    {
        $stock = $this->materials->stockOverview($project);
        $orders = PurchaseOrder::query()->whereIn('id', DB::table('cons_requisition_orders as ro')
            ->join('cons_requisitions as r', 'r.id', '=', 'ro.requisition_id')->where('r.project_id', $project->id)->select('ro.purchase_order_id'))
            ->whereIn('status', ['approved', 'partial', 'pending'])->with('vendor:id,name')->get();

        return [
            'stock' => $stock,
            'stock_value' => round(collect($stock)->sum('value'), 2),
            'low' => collect($stock)->where('low', true)->values()->all(),
            'consumption' => $this->materials->consumption($project),
            'open_orders' => $orders->map(fn (PurchaseOrder $po) => [
                'id' => $po->id, 'po_no' => $po->po_no, 'vendor' => $po->vendor?->name, 'status' => $po->status, 'total' => $po->total,
            ])->values()->all(),
        ];
    }
}
